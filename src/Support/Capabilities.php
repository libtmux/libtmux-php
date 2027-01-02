<?php

declare(strict_types=1);

namespace LibTmux\Support;

use LibTmux\Exception\UnsupportedFeature;
use LibTmux\Exception\UnsupportedVersion;
use LibTmux\PaneTarget;
use LibTmux\ProgramJob;
use LibTmux\Server;
use LibTmux\Transport\Program;

/** @internal */
final class Capabilities
{
    private const array RAW_APIS = [Server::class . '::raw', Server::class . '::batch'];
    // These work from the floor. TmuxVersion::requireCore() refuses an older daemon before any command is sent.
    private const array FLOOR = ['since' => TmuxVersion::MINIMUM, 'handling' => 'refuse', 'error' => UnsupportedVersion::class];

    public const array FEATURES = [
        'pane-output' => [
            'name' => 'Observe pane output', 'summary' => 'Read pane output as it is written. The tmux client and server must be the same release: 3.7, 3.7a or 3.8.',
            'since' => '3.7', 'clientDaemonPairs' => [['3.7', '3.7'], ['3.7a', '3.7a'], ['3.8', '3.8']],
            'handling' => 'refuse', 'error' => UnsupportedFeature::class,
            'apis' => [Server::class . '::watchOutput'], 'commands' => [['command' => 'attach-session', 'flags' => ['-E', '-f']]],
        ],
        'buffer-delete-named' => [
            'name' => 'Delete a named buffer', 'summary' => 'Remove the requested paste buffer by name.',
            'since' => '3.4', 'handling' => 'refuse', 'error' => UnsupportedFeature::class,
            'apis' => self::RAW_APIS, 'commands' => [['command' => 'delete-buffer', 'flags' => ['-b']]],
        ],
        'buffer-rename' => [
            'name' => 'Rename a named buffer', 'summary' => 'Rename the requested paste buffer by name.',
            'since' => '3.4', 'handling' => 'refuse', 'error' => UnsupportedFeature::class,
            'apis' => self::RAW_APIS, 'commands' => [['command' => 'set-buffer', 'flags' => ['-b', '-n']]],
        ],
        'program-argv' => [
            'name' => 'Start a program from literal arguments', 'summary' => 'Start a program from an executable and literal arguments. No shell parses them.',
            ...self::FLOOR,
            'apis' => [Program::class . '::argv', Server::class . '::newSession', PaneTarget::class . '::splitHorizontal'],
            'commands' => [['command' => 'new-session'], ['command' => 'split-window']],
        ],
        'program-owned' => [
            'name' => 'Run an owned program',
            'summary' => 'Run a program on its own terminal in a private server from Linux PHP CLI. Wait for its exit code or signal, read its final screen and up to 200 rows of history within 1 MiB, and close it to end the program and remove its session alone.',
            // tmux 3.7 is the first release that looks for unread output on every pane before it marks the pane dead.
            // It is also the first with `capture-pane -F` and `-L`, which a wait uses.
            'since' => '3.7', 'handling' => 'refuse', 'error' => UnsupportedFeature::class,
            'apis' => [Server::class . '::startProgram', ProgramJob::class . '::wait', ProgramJob::class . '::close'],
            // Every command a start, its recovery, a wait and a close send. Each travels inside the library's `if-shell` guard.
            'commands' => [
                ['command' => 'set-option', 'flags' => ['-s', '-u', '-q', '-p', '-t']],
                ['command' => 'new-session', 'flags' => ['-d', '-P', '-F', '-e', '-s']],
                ['command' => 'respawn-pane', 'flags' => ['-k', '-t']],
                ['command' => 'display-message', 'flags' => ['-p', '-I', '-t']],
                ['command' => 'show-hooks', 'flags' => ['-g', '-w', '-p', '-t']],
                ['command' => 'capture-pane', 'flags' => ['-p', '-e', '-F', '-J', '-L', '-N', '-T', '-S', '-E', '-t']],
                ['command' => 'list-sessions', 'flags' => ['-F']],
                ['command' => 'list-panes', 'flags' => ['-s', '-t', '-F']],
                ['command' => 'kill-session', 'flags' => ['-t']],
                ['command' => 'start-server'],
            ],
        ],
    ];
    public const array WORKAROUNDS = [
        'run-shell-output-in-copy-mode' => [
            'name' => 'Native shell output', 'summary' => 'Refuse shell output on releases that redirect it into a pane.',
            'releases' => ['3.3a', '3.4'], 'handling' => 'refuse',
            'apis' => self::RAW_APIS, 'commands' => [['command' => 'run-shell']],
        ],
        'break-pane-misnames-windows' => [
            'name' => 'Break a pane into a window', 'summary' => 'Refuse a break on the release that misnames the new window.',
            'releases' => ['3.7'], 'handling' => 'refuse',
            'apis' => self::RAW_APIS, 'commands' => [['command' => 'break-pane']],
        ],
        'split-window-percent-size' => [
            'name' => 'Split by percentage', 'summary' => 'Encode the split percentage in the portable size form.',
            'releases' => ['3.4'], 'handling' => 'repair',
            'apis' => [PaneTarget::class . '::splitHorizontal'], 'commands' => [['command' => 'split-window', 'flags' => ['-p', '-l']]],
        ],
    ];

    public static function requireOutputPair(string $client, string $daemon): void
    {
        if (!in_array([$client, $daemon], self::FEATURES['pane-output']['clientDaemonPairs'], true)) {
            throw new UnsupportedFeature("Pane output requires a qualified matching tmux client and daemon. Found client $client and daemon $daemon.");
        }
    }

    /** @param key-of<self::FEATURES> $id */
    public static function requireFeature(string $id, string $release): void
    {
        if (!TmuxVersion::atLeast($release, self::FEATURES[$id]['since'])) {
            throw new UnsupportedFeature("tmux $release does not support $id.");
        }
    }

    /**
     * @param non-empty-list<string> $arguments
     * @return non-empty-list<string>
     */
    public static function prepare(array $arguments, string $release): array
    {
        $id = match ($arguments[0]) {
            'delete-buffer' => ($arguments[1] ?? null) === '-b' ? 'buffer-delete-named' : null,
            'set-buffer' => ($arguments[3] ?? null) === '-n' ? 'buffer-rename' : null,
            'run-shell' => 'run-shell-output-in-copy-mode',
            'break-pane' => 'break-pane-misnames-windows',
            'split-window' => 'split-window-percent-size',
            default => null,
        };
        if ($id === null) {
            return $arguments;
        }
        if (isset(self::FEATURES[$id])) {
            self::requireFeature($id, $release);
        }
        $workaround = self::WORKAROUNDS[$id] ?? null;
        if ($workaround === null || !in_array($release, $workaround['releases'], true)) {
            return $arguments;
        }
        if ($workaround['handling'] === 'refuse') {
            throw new UnsupportedFeature("tmux $release does not support $id.");
        }
        // The typed split puts its size before the target and the program's -- boundary.
        if (($arguments[6] ?? null) === '-p' && isset($arguments[7])) {
            $arguments[6] = '-l';
            $arguments[7] .= '%';
        }

        return $arguments;
    }
}
