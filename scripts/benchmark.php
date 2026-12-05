<?php

declare(strict_types=1);

use LibTmux\BatchState;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneRow;
use LibTmux\Query\PaneFields;
use LibTmux\Server;
use LibTmux\Tests\Support\TmuxFixture;
use LibTmux\Transport\CommandResult;
use LibTmux\Transport\CommandRunner;
use LibTmux\Transport\Deadline;
use LibTmux\Transport\OutputPolicy;
use LibTmux\Transport\Program;
use LibTmux\Transport\SyncCommandRunner;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

TmuxFixture::prepareExampleEnvironment();

function workload(string $mode): array
{
    $runner = new class implements CommandRunner {
        public int $calls = 0;
        private SyncCommandRunner $transport;

        public function __construct()
        {
            $this->transport = new SyncCommandRunner();
        }

        public function run(array $argv, Deadline $deadline, array $environment = [], string $stdin = '', ?callable $cancelled = null, OutputPolicy $output = new OutputPolicy()): CommandResult
        {
            ++$this->calls;

            return $this->transport->run($argv, $deadline, $environment, $stdin, $cancelled, $output);
        }
    };
    $server = Server::createPrivate(runner: $runner);
    $socket = $server->socketPath;
    try {
        $session = $server->newSession('benchmark', Program::argv('sleep', '60'));
        $session->pane->splitHorizontal(Program::argv('sleep', '60'));
        $before = $server->snapshot();
        $server->linkWindow($before->windows()->one()->id, $session->id, 2);
        $daemon = (int) trim($server->raw(['display-message', '-p', '#{pid}']));
        $children = new Process(['tmux', '-N', '-S', $socket, 'list-panes', '-a', '-F', '#{pane_pid}']);
        $children->mustRun();
        $pids = array_unique([$daemon, ...array_map('intval', explode("\n", trim($children->getOutput())))]);
        if (count($pids) !== 3 || min($pids) <= 1) {
            throw new RuntimeException('Expected one private daemon and two pane processes.');
        }
        $commands = [
            ['set-option', '-g', '@bench', 'one'],
            ['show-options', '-gqv', '@bench'],
            ['set-option', '-g', '@bench', 'two'],
            ['show-options', '-gqv', '@bench'],
            ['list-panes', '-a', '-F', '#{pane_id}'],
        ];
        $calls = $runner->calls;
        $start = hrtime(true);
        $replies = [];
        if ($mode === 'individual') {
            foreach ($commands as $command) {
                $replies[] = $server->raw($command);
            }
        } else {
            foreach ($server->batch($commands) as $item) {
                if ($item->state !== BatchState::Completed || $item->result === null) {
                    throw new RuntimeException('The batch did not acknowledge a command.', previous: $item->error);
                }
                $replies[] = $item->result->stdout;
            }
        }
        $milliseconds = (hrtime(true) - $start) / 1e6;
        $calls = $runner->calls - $calls;
        $snapshot = $server->snapshot();
        $observed = [
            'selected' => $snapshot->panes()->matching(PaneFields::width()->gt(0))->map(static fn(Pane $p): string => $p->id->value),
            'linked_rows' => $snapshot->paneRows()->map(static fn(PaneRow $r): array => [$r->link->sessionId->value, $r->link->index, $r->pane->id->value]),
            'replies' => $replies,
            'attached_clients' => $snapshot->clients()->count(),
        ];
        if ($replies[1] !== "one\n" || $replies[3] !== "two\n" || count($observed['selected']) !== 2 || count($observed['linked_rows']) !== 4 || $observed['attached_clients'] !== 0) {
            throw new RuntimeException('The workload lost a reply, a linked row or a pane.');
        }
    } finally {
        $server->close();
    }
    $deadline = Deadline::afterSeconds(2);
    do {
        clearstatcache();
        $live = array_filter($pids, static function (int $pid): bool {
            $stat = @file_get_contents("/proc/$pid/stat");

            return is_string($stat) && !str_starts_with(substr($stat, strrpos($stat, ')') + 2), 'Z');
        });
        $deadline->check();
        if ($live !== []) {
            usleep(10000);
        }
    } while ($live !== []);
    if (file_exists($socket)) {
        throw new RuntimeException('The private socket survived teardown.');
    }

    return ['engine' => 'ordinary', 'tmux' => $snapshot->release, 'mode' => $mode, 'elapsed_ms' => $milliseconds, 'workload_clients_launched' => $calls, 'live_owned_processes_after_close' => count($live), 'observations' => $observed];
}

$individual = workload('individual');
$batch = workload('batch');
if ($individual['observations'] !== $batch['observations']) {
    throw new RuntimeException('Individual and batched commands produced different results.');
}
echo json_encode([$individual, $batch], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
