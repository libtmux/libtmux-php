<?php

declare(strict_types=1);

namespace LibTmux\Format;

use LibTmux\Support\TmuxVersion;
use InvalidArgumentException;
use LibTmux\Model\Client;
use LibTmux\Model\Pane;
use LibTmux\Model\PaneId;
use LibTmux\Model\Session;
use LibTmux\Model\SessionId;
use LibTmux\Model\Window;
use LibTmux\Model\WindowId;
use LibTmux\Model\WindowLink;
use UnexpectedValueException;

/**
 * @internal
 * @phpstan-type Definition array{string, string, 2?: string}
 */
final class Catalogue
{
    /** Native field => [PHP method, scalar kind, optional minimum release]. */
    public const array FIELDS = [
        Pane::class => [
            'pane_id' => ['id', 'pane-id'],
            'window_id' => ['windowId', 'window-id'],
            'pane_width' => ['width', 'uint'],
            'pane_height' => ['height', 'uint'],
            'pane_active' => ['active', 'bool'],
            'pane_title' => ['title', 'text'],
            'pane_current_command' => ['currentCommand', 'text'],
            'pane_dead' => ['dead', 'bool'],
            'pane_dead_status' => ['exitStatus', 'nullable-uint'],
            'pane_left' => ['left', 'int'],
            'pane_top' => ['top', 'int'],
            'pane_floating_flag' => ['floating', 'bool', '3.8'],
            'pane_modal_flag' => ['modal', 'bool', '3.8'],
            'pane_z' => ['z', 'nullable-uint', '3.8'],
        ],
        Window::class => [
            'window_id' => ['id', 'window-id'],
            'window_name' => ['name', 'text'],
            'window_width' => ['width', 'uint'],
            'window_height' => ['height', 'uint'],
            'window_panes' => ['paneCount', 'uint'],
            'window_layout' => ['rawLayout', 'text'],
            'window_visible_layout' => ['rawVisibleLayout', 'text'],
            'window_zoomed_flag' => ['zoomed', 'bool'],
        ],
        WindowLink::class => [
            'window_id' => ['windowId', 'window-id'],
            'session_id' => ['sessionId', 'session-id'],
            'window_index' => ['index', 'uint'],
            'window_active' => ['active', 'bool'],
        ],
        Session::class => [
            'session_id' => ['id', 'session-id'],
            'session_name' => ['name', 'text'],
            'session_windows' => ['linkCount', 'uint'],
        ],
        Client::class => [
            'client_name' => ['name', 'text'],
            'client_tty' => ['tty', 'text'],
            'client_pid' => ['pid', 'uint'],
            'client_created' => ['created', 'uint'],
            'session_id' => ['sessionId', 'nullable-session-id'],
        ],
    ];

    public const array RELATIONS = [
        Pane::class => ['window' => ['one', Window::class]],
        Window::class => ['panes' => ['many', Pane::class]],
        WindowLink::class => ['window' => ['one', Window::class], 'session' => ['one', Session::class]],
        Session::class => ['windowLinks' => ['many', WindowLink::class]],
        Client::class => ['session' => ['one', Session::class]],
    ];

    public const array DERIVED = [
        Pane::class => ['placement_kind' => ['placementKind', 'placement']],
    ];

    /** @return array<string, Definition> */
    public static function fields(string $model): array
    {
        return self::FIELDS[$model] ?? throw new InvalidArgumentException("Unknown observation model $model.");
    }

    /** @return list<string> */
    public static function operators(string $kind): array
    {
        return match ($kind) {
            'text' => ['eq', 'in', 'contains', 'starts_with', 'ends_with', 'pcre'],
            'int', 'uint' => ['eq', 'in', 'gt', 'gte', 'lt', 'lte'],
            'nullable-uint' => ['eq', 'in', 'gt', 'gte', 'lt', 'lte', 'is_null'],
            'nullable-session-id' => ['eq', 'in', 'is_null'],
            'bool', 'placement', 'pane-id', 'window-id', 'session-id' => ['eq', 'in'],
            default => [],
        };
    }

    /**
     * @param list<string> $models
     * @param list<string> $omit
     * @return list<string>
     */
    public static function projection(array $models, string $version, array $omit = []): array
    {
        $fields = [];
        foreach ($models as $model) {
            foreach (self::fields($model) as $token => $definition) {
                if (isset($definition[2]) && !TmuxVersion::atLeast($version, $definition[2])) {
                    continue;
                }
                if (!in_array($token, $omit, true)) {
                    $fields[$token] = true;
                }
            }
        }

        return array_keys($fields);
    }

    /** @param list<string> $tokens */
    public static function template(array $tokens): string
    {
        return implode("\t", array_map(static fn(string $token): string => '"#{q:' . $token . '}"', $tokens));
    }

    public static function convert(string $kind, string $bytes): string|int|bool|null
    {
        return match ($kind) {
            'text' => $bytes,
            'uint' => Scalar::integer($bytes),
            'int' => Scalar::integer($bytes, signed: true),
            'nullable-uint' => $bytes === '' ? null : Scalar::integer($bytes),
            'bool' => Scalar::boolean($bytes),
            'pane-id' => (new PaneId($bytes))->value,
            'window-id' => (new WindowId($bytes))->value,
            'session-id' => (new SessionId($bytes))->value,
            'nullable-session-id' => $bytes === '' ? null : (new SessionId($bytes))->value,
            default => throw new UnexpectedValueException("Unknown FORMAT scalar kind $kind."),
        };
    }
}
