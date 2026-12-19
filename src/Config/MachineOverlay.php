<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Config;

use Milpa\Runtime\Config;

/**
 * What the machine wrote, laid over what the human wrote.
 *
 * `config/app.php` belongs to the human: it is a template, it carries the comments, and it is the
 * file a person opens. `.milpa/` belongs to the machine — it already holds the constitution, which
 * a governed rite writes and nobody edits by hand. Configuration changed through a governed
 * operation lands there, beside it, for the same reason.
 *
 * THE MACHINE'S VALUE WINS, and not by hierarchy. It wins because it passed through consent and
 * left an acta, and a consented change that a silent hand edit overwrites is exactly the hole
 * greenhouse decisions/0027 named — an operation that can relax the gate while the gate goes on
 * reporting that it governs.
 *
 * The human does not lose authority; the same path is open to them, which is the point.
 *
 * WHAT THIS DELIBERATELY DOES NOT DO is forbid editing the file. Nobody takes an editor away from
 * anyone. A key declared in both places is DIVERGENCE, and divergence is detected rather than
 * prevented — the shape this family already uses for its mirrored actas.
 */
final class MachineOverlay
{
    /** Where a governed operation writes. Beside the constitution, in the directory the machine owns. */
    public const RUTA = '/.milpa/agent.json';

    /**
     * The human's configuration with the machine's on top.
     *
     * The merge is RECURSIVE for arrays and replacing for everything else: writing
     * `agent.instructions` must not erase `agent.compaction` that nobody touched. A flat
     * `array_replace` would do exactly that, and it would look like it worked.
     *
     * @param array<string, mixed> $delHumano lo que devuelve config/app.php
     *
     * @return array<string, mixed>
     */
    public static function sobre(array $delHumano, string $root): array
    {
        return array_replace_recursive($delHumano, self::read($root)['values']);
    }

    /**
     * Resolve the public settings for both the operator and the per-house session file.
     * A broken source must never turn a rollback into an opt-in by exposing a lower layer.
     * Secrets and the booted container are deliberately outside this decision.
     *
     * @internal
     *
     * @return array{config: array{ledger: array{writeV2: bool, ...}, ...}, declared_twice: list<string>, written_by_the_machine: bool}
     */
    public static function agent(string $root): array
    {
        $human = self::app($root);
        $machine = self::read($root);
        $public = array_replace_recursive($human ?? [], $machine['values']);
        $agent = \is_array($public['agent'] ?? null) ? $public['agent'] : [];
        $agent['ledger'] = \is_array($agent['ledger'] ?? null) ? $agent['ledger'] : [];
        $agent['ledger']['writeV2'] = $human !== null && $machine['valid']
            && (new Config($public))->get('agent.ledger.writeV2') === true;

        return [
            'config' => $agent,
            'declared_twice' => self::conflicts($human ?? [], $machine['values']),
            'written_by_the_machine' => is_file($root . self::RUTA),
        ];
    }

    /** @return array<string, mixed>|null A valid empty configuration still accepts an explicit overlay. */
    private static function app(string $root): ?array
    {
        $file = $root . '/config/app.php';
        if (!is_file($file)) {
            return null;
        }
        // A damaged PHP opening tag would otherwise print the file on every store lookup.
        ob_start();
        try {
            $settings = @include $file;

            return \is_array($settings) ? $settings : null;
        } catch (\Throwable) {
            return null;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Las llaves que los DOS declararon — lo que este diseño no puede prevenir y sí puede decir.
     *
     * Prohibir la edición a mano no está a nuestro alcance: nadie le quita a nadie su editor. Lo que
     * sí se puede es no dejar que la divergencia sea invisible, y ésa es la forma que esta familia ya
     * usa para sus actas espejadas — un duplicado sin detector es una mentira futura.
     *
     * La ruta se devuelve punteada (`agent.instructions`) porque es como se pide en `Config::get()`,
     * y así lo que el reporte dice se puede copiar tal cual a la operación que lo va a corregir.
     *
     * @param array<string, mixed> $delHumano lo que devuelve config/app.php
     *
     * @return list<string> rutas punteadas, ordenadas
     */
    public static function divergencias(array $delHumano, string $root): array
    {
        return self::conflicts($delHumano, self::read($root)['values']);
    }

    /**
     * @param array<string, mixed> $human
     * @param array<string, mixed> $machine
     *
     * @return list<string>
     */
    private static function conflicts(array $human, array $machine): array
    {
        $rutas = self::comunes($human, $machine, '');
        sort($rutas);

        return $rutas;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     *
     * @return list<string>
     */
    private static function comunes(array $a, array $b, string $prefijo): array
    {
        $rutas = [];

        foreach ($b as $llave => $valor) {
            if (! \array_key_exists($llave, $a)) {
                continue;
            }

            $ruta = $prefijo === '' ? (string) $llave : $prefijo . '.' . $llave;

            // Se BAJA mientras los dos sean arreglos: declarar `agent` en ambos no es divergencia si
            // adentro tocan llaves distintas. Reportar el padre diría que chocan cuando conviven.
            if (\is_array($valor) && \is_array($a[$llave])) {
                $rutas = array_merge($rutas, self::comunes($a[$llave], $valor, $ruta));

                continue;
            }

            $rutas[] = $ruta;
        }

        return $rutas;
    }

    /**
     * An unreadable overlay leaves the human configuration intact. A stray comma must never
     * erase the application's instructions or deadlines, or manufacture a conflict.
     *
     * Only a missing overlay or a valid JSON object can authorize a format change.
     * Associative decoding alone cannot distinguish an empty object from an empty list.
     *
     * @return array{values: array<string, mixed>, valid: bool}
     */
    private static function read(string $root): array
    {
        $file = $root . self::RUTA;
        if (!is_file($file)) {
            return ['values' => [], 'valid' => self::absent($file)];
        }
        $json = (string) @file_get_contents($file);
        $overlay = json_decode($json, true);

        return [
            'values' => \is_array($overlay) ? $overlay : [],
            'valid' => \is_array($overlay) && str_starts_with(ltrim($json), '{'),
        ];
    }

    /** A failed lookup under an inaccessible directory cannot prove the overlay is absent. */
    private static function absent(string $file): bool
    {
        $parent = \dirname($file);
        if (!file_exists($parent) && !is_link($parent)) {
            return true;
        }

        return is_dir($parent) && is_executable($parent) && !file_exists($file) && !is_link($file);
    }
}
