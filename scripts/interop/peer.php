<?php

declare(strict_types=1);

use LibTmux\Exception\UnrepresentableFilter;
use LibTmux\Format\Catalogue;
use LibTmux\Model\Client;
use LibTmux\Model\Observation;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneId;
use LibTmux\Model\Session;
use LibTmux\Model\SessionId;
use LibTmux\Model\Window;
use LibTmux\Model\WindowId;
use LibTmux\Query\ClientFields;
use LibTmux\Query\Filter;
use LibTmux\Query\FilterCodec;
use LibTmux\Query\PaneFields;
use LibTmux\Query\PcrePattern;
use LibTmux\Query\SessionFields;
use LibTmux\Query\WindowFields;
use LibTmux\Query\WireProfile;
use LibTmux\Server;
use LibTmux\Snapshot;

const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

require $argv[1] . '/vendor/autoload.php';

function matches(Filter $filter, array $rows): array
{
    return array_map(static fn(Observation $row): bool => $filter->matches($row), $rows);
}

function readModels(Snapshot $snapshot): array
{
    return [
        'pane' => [Pane::class, PaneFields::class, $snapshot->panes()->toArray(), 'pane_id'],
        'window' => [Window::class, WindowFields::class, $snapshot->windows()->toArray(), 'window_id'],
        'session' => [Session::class, SessionFields::class, $snapshot->sessions()->toArray(), 'session_id'],
        'client' => [Client::class, ClientFields::class, $snapshot->clients()->toArray(), 'client_name'],
    ];
}

function evaluateDocument(string $model, WireProfile $profile, array $document, array $rows): array
{
    $fromMap = matches(FilterCodec::decode($model, $document, $profile), $rows);
    $wire = json_encode($document, JSON_FLAGS);
    $fromJson = matches(FilterCodec::decode($model, $wire, $profile), $rows);
    if ($fromMap !== $fromJson) {
        throw new RuntimeException('PHP produced different matches for the same document supplied as JSON and an array.');
    }

    return $fromMap;
}

function reverse(array $models): array
{
    $documents = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $results = [];
    foreach ($documents as $label => $case) {
        [$model, , $rows] = $models[$case['model']];
        $profile = WireProfile::from($case['profile']);
        try {
            $results[$label] = evaluateDocument($model, $profile, $case['document'], $rows);
        } catch (InvalidArgumentException $failure) {
            $results[$label] = ['refusal' => $failure::class, 'message' => $failure->getMessage()];
        }
    }

    return $results;
}

/** tmux validates native titles. Replace the first title to exercise PHP's byte-preserving row contract. */
function malformedTitle(Snapshot $snapshot, array $rows): array
{
    $values = [];
    foreach (array_keys(Catalogue::fields(Pane::class)) as $field) {
        $values[$field] = $rows[0]->value($field);
    }
    if ($values['pane_title'] !== 'café brown') {
        throw new RuntimeException('Missing first pane for malformed-title comparison.');
    }
    $values['pane_title'] = "caf\xff brown";
    $rows[0] = new Pane($snapshot, $values);
    $title = PaneFields::title();

    $filters = [
        'contains-ascii' => $title->contains('caf'),
        'prefix-ascii' => $title->startsWith('caf'),
        'suffix-ascii' => $title->endsWith('brown'),
        'contains-empty' => $title->contains(''),
        'not-contains' => $title->contains('caf')->not(),
        'eq-ascii' => $title->eq('caf'),
        'member-ascii' => $title->in('caf'),
    ];
    $results = [];
    foreach ($filters as $label => $filter) {
        try {
            $results[$label] = [
                'model' => 'pane',
                'document' => FilterCodec::toArray($filter),
                'matches' => matches($filter, $rows),
            ];
        } catch (UnrepresentableFilter $failure) {
            $results[$label] = ['refusal' => $failure::class];
        }
    }

    return $results;
}

function forward(array $models, string $release): array
{
    $cases = [];
    $refusals = [];
    $keys = [];

    $record = static function (
        string $label,
        string $target,
        Filter $filter,
        WireProfile $profile = WireProfile::RustV1,
    ) use (&$cases, $models): void {
        [$model, , $rows] = $models[$target];
        $wire = FilterCodec::encode($filter, $profile);
        $document = FilterCodec::toArray($filter, $profile);
        if (json_decode($wire, true, flags: JSON_THROW_ON_ERROR) !== $document) {
            throw new RuntimeException("PHP encode and toArray disagree at $label.");
        }
        $expected = matches($filter, $rows);
        if (evaluateDocument($model, $profile, $document, $rows) !== $expected) {
            throw new RuntimeException("PHP's decoded predicate disagrees with the original at $label.");
        }
        $cases[$label] = [
            'model' => $target,
            'profile' => $profile->value,
            'document' => $document,
            'matches' => $expected,
        ];
    };

    $atBoundary = static function (string $label, string $target, Filter $filter) use ($record, &$refusals): void {
        try {
            FilterCodec::encode($filter);
        } catch (UnrepresentableFilter $failure) {
            $refusals[$label] = ['refusal' => $failure::class, 'message' => $failure->getMessage()];

            return;
        }
        $record($label, $target, $filter);
    };

    $idClasses = ['pane-id' => PaneId::class, 'session-id' => SessionId::class, 'window-id' => WindowId::class];
    foreach ($models as $target => [$model, $factory, $rows, $identity]) {
        if ($rows === []) {
            throw new RuntimeException("No native $target rows.");
        }
        $keys[$target] = array_map(static fn(Observation $row): mixed => $row->value($identity), $rows);
        $catalogue = Catalogue::fields($model);
        [$identityMethod] = $catalogue[$identity];
        $oneFilter = $factory::$identityMethod()->in();
        foreach (['and' => 'allOf', 'or' => 'anyOf'] as $operator => $method) {
            $record("$target.group.$operator.empty", $target, Filter::$method($model));
            $record("$target.group.$operator.singleton", $target, Filter::$method($model, $oneFilter));
        }

        foreach (FilterCodec::FIELDS[$model] as $field) {
            [$method, $kind] = $catalogue[$field];
            $descriptor = $factory::$method();
            $sample = $rows[0]->value($field);
            $idClass = $idClasses[$kind] ?? null;
            if ($idClass !== null) {
                $sample = new $idClass($sample);
            }
            $label = "$target.$field";
            $record("$label.eq", $target, $descriptor->eq($sample));
            $record("$label.in", $target, $descriptor->in($sample, $sample));
            $record("$label.in.empty", $target, $descriptor->in());
            if ($kind === 'text') {
                $atBoundary("$label.contains", $target, $descriptor->contains($sample));
                $atBoundary("$label.starts", $target, $descriptor->startsWith($sample));
                $atBoundary("$label.ends", $target, $descriptor->endsWith($sample));
                $atBoundary("$label.contains.empty", $target, $descriptor->contains(''));
                $atBoundary("$label.eq.blank", $target, $descriptor->eq(''));
                $atBoundary("$label.in.blank", $target, $descriptor->in($sample, ''));
                $atBoundary("$label.not.eq.blank", $target, $descriptor->eq('')->not());
            } elseif ($kind === 'bool') {
                $record("$label.inverse", $target, $descriptor->eq(!$sample));
            } elseif ($kind === 'int' || $kind === 'uint') {
                foreach (['gte', 'gt', 'lte', 'lt'] as $op) {
                    $record("$label.$op", $target, $descriptor->$op($sample));
                }
                $record("$label.between", $target, $descriptor->between($sample, $sample));
                $record("$label.upper", $target, $descriptor->lte($kind === 'uint' ? 4294967295 : 2147483647));
                $record("$label.lower", $target, $descriptor->gte($kind === 'uint' ? 0 : -2147483648));
            } elseif ($idClass !== null) {
                $prefix = substr((string) $sample, 0, 1);
                $record("$label.missing", $target, $descriptor->eq(new $idClass($prefix . '999')));
                $record("id.$target.outside-u32", $target, $descriptor->eq(new $idClass($prefix . '4294967296')));
            } else {
                throw new RuntimeException("No peer test for catalogue kind $kind.");
            }
        }
    }

    $active = PaneFields::active()->eq(true);
    $inactive = PaneFields::active()->eq(false);
    $wide = PaneFields::width()->gte(100);
    $record('active.true', 'pane', $active);
    $record('active.false', 'pane', $inactive);
    $record('ts.active.true', 'pane', $active, WireProfile::TypeScriptV1);
    $record('ts.active.false', 'pane', $inactive, WireProfile::TypeScriptV1);
    $record('width.100', 'pane', $wide);
    $record('bool.and.or.not', 'pane', $active->and($wide->not())->or($inactive->and($wide)));
    $record('text.utf8', 'pane', PaneFields::title()->eq('café brown'));

    $set = PaneFields::width()->in(...array_fill(0, 128, 40));
    foreach ([32, 33] as $total) {
        $atBoundary("budget.sets.$total", 'pane', $set->and(...array_fill(0, $total - 1, $set)));
    }
    foreach ([23, 24] as $levels) {
        $nested = Filter::allOf(Pane::class);
        for ($level = 0; $level < $levels; ++$level) {
            $nested = $nested->not();
        }
        $atBoundary("budget.empty.depth.$levels", 'pane', $nested);
    }
    foreach ([127, 128] as $leaves) {
        $alwaysTrue = Filter::allOf(Pane::class);
        $half = Filter::anyOf(Pane::class, ...array_fill(0, $leaves, $alwaysTrue));
        $atBoundary("budget.empty.leaves.$leaves", 'pane', $half->and($half));
    }
    $unsupported = [
        'ts.width' => [$wide, WireProfile::TypeScriptV1],
        'ts.polarity.not' => [$active->not(), WireProfile::TypeScriptV1],
        'ts.prefix' => [PaneFields::title()->startsWith('caf'), WireProfile::TypeScriptV1],
        'ts.pcre' => [PaneFields::title()->matches(new PcrePattern('/é/u')), WireProfile::TypeScriptV1],
        'rust.pcre' => [PaneFields::title()->matches(new PcrePattern('/é/u')), WireProfile::RustV1],
        'rust.invalid-utf8' => [PaneFields::title()->eq("\xff"), WireProfile::RustV1],
        'rust.wide-int' => [PaneFields::width()->eq(4294967296), WireProfile::RustV1],
        'rust.signed-overflow' => [PaneFields::left()->eq(2147483648), WireProfile::RustV1],
        'rust.relation' => [WindowFields::panes()->any($active), WireProfile::RustV1],
    ];
    foreach ($unsupported as $label => [$filter, $profile]) {
        try {
            FilterCodec::encode($filter, $profile);
        } catch (UnrepresentableFilter $failure) {
            $refusals[$label] = ['refusal' => $failure::class, 'message' => $failure->getMessage()];

            continue;
        }
        throw new RuntimeException("PHP exported an unsupported $label filter.");
    }
    foreach (['empty' => [], 'singleton' => [FilterCodec::toArray($active)['expr']]] as $arity => $children) {
        foreach (['or', 'and'] as $operator) {
            $label = "junction.$operator.$arity";
            $document = ['version' => 1, 'target' => 'pane', 'expr' => ['op' => $operator, 'args' => $children]];
            try {
                FilterCodec::decode(Pane::class, $document);
            } catch (InvalidArgumentException $failure) {
                $refusals[$label] = ['refusal' => $failure::class];

                continue;
            }
            throw new RuntimeException("PHP accepted a $label Rust wire document.");
        }
    }

    return ['cases' => $cases, 'negatives' => $refusals, 'keys' => $keys, 'release' => $release];
}

$server = Server::connect(socketPath: $argv[3], executable: $argv[2]);
try {
    $snapshot = $server->snapshot();
    $models = readModels($snapshot);
    if (array_diff(FilterCodec::TARGETS, array_keys($models)) !== []
        || array_diff(array_keys($models), FilterCodec::TARGETS) !== []) {
        throw new RuntimeException('The verifier needs a native row source for each advertised wire target.');
    }
    $result = match ($argv[4]) {
        'forward' => forward($models, $snapshot->release),
        'reverse' => reverse($models),
        'malformed' => malformedTitle($snapshot, $models['pane'][2]),
        default => throw new InvalidArgumentException('Unknown peer mode.'),
    };
    echo json_encode($result, JSON_FLAGS);
} finally {
    $server->close();
}
