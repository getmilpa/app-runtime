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

namespace Milpa\AppRuntime\Tui;

/**
 * Formats the question, effect ceiling and exact promotion the person is being asked to approve.
 *
 * @internal
 */
final readonly class AgentQuestionView
{
    public function __construct(private int $width)
    {
    }

    /**
     * The gate's declared effect ceiling as tightenable axes, most-commonly-tightened first — so a
     * human can see what «sí, pero…» could lower (greenhouse evidence/0299), or `null` when the gate
     * carries no ceiling. Reads only `base` from the question's `why` (the trusted declared ceiling).
     */
    public function ceiling(?string $why): ?string
    {
        if ($why === null || $why === '') {
            return null;
        }
        $datos = json_decode($why, true);
        $base = \is_array($datos) ? ($datos['base'] ?? null) : null;
        if (! \is_array($base)) {
            return null;
        }
        $ejes = [];
        foreach (['authority', 'reversibility', 'mutation', 'externality', 'subject'] as $eje) {
            if (\is_string($base[$eje] ?? null)) {
                $ejes[] = $eje . '=' . $base[$eje];
            }
        }

        return $ejes === [] ? null : implode(' · ', $ejes);
    }

    /**
     * Sobre QUÉ se está pidiendo permiso, en castellano y no en JSON.
     *
     * `SessionPolicy` guarda los argumentos con `json_encode` porque es un dato y ahí tiene que ser
     * exacto — el stream lo relee, y una frase no se puede reproyectar. Pero pedirle a un humano que
     * autorice algo enseñándole `{"name":"HelloPlugin"}` le cobra el trabajo de parsear justo en el
     * momento en que tiene que decidir. **Pintar el dato es trabajo de la superficie**, que es la
     * misma razón por la que el resultado crudo de las herramientas dejó de anexarse a la respuesta.
     *
     * Si no parsea, se enseña tal cual: inventar una frase sobre algo que no se entendió sería peor
     * que el JSON, porque el JSON al menos es cierto.
     */
    public static function summary(?string $why): string
    {
        if ($why === null || $why === '') {
            return 'sin argumentos';
        }

        $datos = json_decode($why, true);
        if (!\is_array($datos) || $datos === []) {
            return $why;
        }

        $partes = [];

        // LO QUE ENTRA A LA CASA VA PRIMERO Y EN CLARO. Un `sandbox:promote` trae el diff del ensayo
        // en `cambios`; el pin califica lo que el humano ENTIENDE pintado (greenhouse decisions/0069),
        // y un mapa JSON enterrado tras los perfiles de efecto no se entiende de un vistazo. El resto
        // sí se deja crudo: sobre eso se está autorizando, y aplanarlo perdería la estructura.
        $cambios = $datos['cambios'] ?? null;
        if (\is_array($cambios) && $cambios !== []) {
            $legibles = [];
            foreach ($cambios as $ruta => $estado) {
                $palabra = match ($estado) {
                    'modified' => 'modificado',
                    'added' => 'nuevo',
                    'deleted' => 'borrado',
                    default => (string) $estado,
                };
                $legibles[] = $ruta . ' (' . $palabra . ')';
            }
            $partes[] = 'cambia: ' . implode(', ', $legibles);
            unset($datos['cambios']);
        }
        // What a promotion lands is painted above the question, quoted (greenhouse decisions/0628): dumped here it
        // was the agent's code again, raw and unquoted.
        unset($datos['lands'], $datos['judged'], $datos['digest']);

        // The effect ceiling (`base`) and this call's floor (`composed`) are surfaced as their OWN
        // lines by the gate render (they carry the axes a «sí, pero…» can lower); here they would only
        // bury the arguments the human is authorizing in raw JSON, so they are dropped from this line.
        unset($datos['base'], $datos['composed']);
        foreach ($datos as $clave => $valor) {
            $partes[] = \is_scalar($valor) || $valor === null
                ? $clave . ' ' . var_export($valor, true)
                : $clave . ' ' . (string) json_encode($valor, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }

        return $partes === [] ? 'sin argumentos' : implode(' · ', $partes);
    }

    /**
     * The lines that show what a promotion would land: the files, each with the code as the house shows it, the
     * digest the yes covers, and what the house recorded of the trial — or none when the question is not a
     * promotion's (greenhouse decisions/0628).
     *
     * @return list<string>
     */
    public function lands(?string $why): array
    {
        $claim = $why === null || $why === '' ? null : json_decode($why, true);
        if (! \is_array($claim) || ! \is_array($claim['lands'] ?? null)) {
            return [];
        }
        $digest = \is_string($claim['digest'] ?? null) ? self::visible($claim['digest']) : '';
        $lines = ['What this promotion lands in the house' . ($digest !== '' ? " — your yes covers exactly these changes ({$digest})" : '') . ':'];
        // Every row of the code carries the quote mark, a wrapped one too: a row of agent-written text must never read as
        // the house's. The rows are cut here by the columns they take on this screen, so the renderer has nothing to wrap.
        $room = max(10, $this->width - 6);
        foreach ($claim['lands'] as $file) {
            if (! \is_array($file)) {
                continue;
            }
            $status = match ($file['status'] ?? null) {
                'added' => 'new file',
                'modified' => 'changed',
                'deleted' => 'deleted',
                default => self::visible((string) ($file['status'] ?? '')),
            };
            // The path is the agent's too: one row, its controls made visible, cut like the code.
            foreach (self::cutByColumns('▸ ' . self::visible((string) ($file['path'] ?? '')) . " ({$status})", $room) as $k => $row) {
                $lines[] = ($k === 0 ? '' : '↪ ') . $row;
            }
            $shown = \is_string($file['shown'] ?? null) ? rtrim($file['shown'], "\n") : '';
            foreach ($shown === '' ? [] : explode("\n", $shown) as $code) {
                foreach (self::cutByColumns(self::visible($code), $room) as $k => $row) {
                    $lines[] = ($k === 0 ? '│ ' : '│↪') . $row;
                }
            }
        }
        $judged = \is_array($claim['judged'] ?? null) ? $claim['judged'] : [];
        $facts = [];
        foreach ($judged as $section => $part) {
            foreach (\is_array($part) ? $part : ['' => $part] as $key => $value) {
                $facts[] = trim($section . ' ' . $key) . ': ' . self::visible(match (true) {
                    \is_string($value) => $value,
                    \is_bool($value) => $value ? 'yes' : 'no',
                    default => (string) json_encode($value),
                });
            }
        }
        if ($facts !== []) {
            $lines[] = 'What the house recorded of the trial — ' . implode('; ', $facts);
        }

        return $lines;
    }

    /**
     * Agent-written text as a terminal shows it and never obeys it (the independent review of greenhouse
     * decisions/0633's terminal half, H2): a carriage return, a bare escape, a backspace or a C1 control rewrote what the
     * screen displayed, so the code read was not the code that would land. Each control is drawn as a visible symbol; a
     * tab becomes spaces.
     */
    public static function visible(string $text): string
    {
        $text = str_replace("\t", '    ', mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace_callback(
            '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}]/u',
            static fn (array $c): string => match (true) {
                mb_ord($c[0]) < 0x20 => mb_chr(0x2400 + mb_ord($c[0])),
                mb_ord($c[0]) === 0x7F => '␡',
                default => sprintf('⟨U+%04X⟩', mb_ord($c[0])),
            },
            $text,
        );

        // Only characters that take one column in every terminal are drawn as themselves (the second independent review
        // of 0633's terminal half, H1): the renderer pads a row by characters, so a wide or zero-width one — an emoji, an
        // ideograph, a combining mark — made the terminal wrap and repaint rows that are not in the diff, and the width a
        // terminal gives an emoji is not one this process can know. Printable ASCII, accented Latin and common typographic
        // punctuation stay readable; anything else is written as its code point, which shows truly what lands.
        return (string) preg_replace_callback(
            '/[^\x{0020}-\x{007E}\x{00A0}-\x{017F}\x{2010}-\x{2027}\x{2400}-\x{2426}\x{2190}-\x{21FF}]/u',
            static fn (array $c): string => sprintf('⟨U+%04X⟩', mb_ord($c[0])),
            $text,
        );
    }

    /**
     * A row cut into pieces of at most `$columns` terminal columns — measured as the renderer measures them, by the columns
     * a character takes and not by how many characters there are: cut by count, a row of wide characters wrapped again
     * inside the renderer, unquoted.
     *
     * @return list<string>
     */
    private static function cutByColumns(string $row, int $columns): array
    {
        if ($row === '') {
            return [''];
        }
        $pieces = [];
        $piece = '';
        foreach (mb_str_split($row) as $char) {
            if ($piece !== '' && \Milpa\Live\Tui\TuiString::visibleLength($piece . $char) > $columns) {
                $pieces[] = $piece;
                $piece = '';
            }
            $piece .= $char;
        }
        $pieces[] = $piece;

        return $pieces;
    }

    /**
     * What this screen showed of the question an answer is for (greenhouse decisions/0633): its id, and the digest of
     * the changes it names, so the answer is refused if another question — or other bytes — is waiting by then.
     *
     * @return array{question?: string, digest?: string}
     */
    public function claim(?string $id, ?string $why): array
    {
        $fact = $why === null || $why === '' ? null : json_decode($why, true);
        $digest = \is_array($fact) && \is_string($fact['digest'] ?? null) ? $fact['digest'] : null;

        return array_filter(['question' => $id, 'digest' => $digest], static fn (?string $value): bool => $value !== null && $value !== '');
    }

    /** The first characters of the digest the frame shows: what a person types to answer a promotion. */
    public function digestPrefix(?string $digest): string
    {
        // Only a digest of the house's own shape yields one; anything else cannot be answered here, and says so.
        return preg_match('/\Adiff:([0-9a-f]{4})[0-9a-f]*\z/', $digest ?? '', $hex) === 1 ? $hex[1] : '';
    }

    /**
     * Show the available choices, requiring a typed prefix for a promotion bound to a diff.
     *
     * @param list<string> $options
     */
    public function instructions(array $options, int $selected, ?string $digest, bool $child): string
    {
        if ($digest !== null) {
            $prefix = $this->digestPrefix($digest);
            return match (true) {
                $prefix === '' => 'this promotion names its changes in a shape the house does not write: it cannot be answered here',
                $child => "type «yes {$prefix}» or «no {$prefix}», then Enter",
                default => "type «yes {$prefix}» or «no {$prefix}» (or your «sí, pero…» ending in {$prefix}), then Enter",
            };
        }

        $etiquetas = [$options[0] ?? \Milpa\AppRuntime\Agent\AffirmativeAnswer::YES, $options[1] ?? 'no', 'escribir la mía'];
        $pintadas = [];
        foreach ($etiquetas as $i => $etiqueta) {
            $pintadas[] = $i === $selected ? "▸ {$etiqueta}" : "  {$etiqueta}";
        }

        return implode('   ', $pintadas) . '   · ← → elegir · Enter';
    }
}
