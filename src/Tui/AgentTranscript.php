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

use Milpa\Live\ValueObjects\Tui\TuiNode;

/**
 * Selects and scrolls the last six turns and the changes visible at a promotion prompt.
 *
 * @internal
 */
final class AgentTranscript
{
    /**
     * How many rows the reader has scrolled UP from the bottom of the transcript.
     *
     * Zero means the newest is on screen, which is where a conversation belongs. greenhouse
     * evidence/0167: the screen announced how many rows were above and no key reached them, so a
     * long answer's opening was unreachable forever — a notice that leads nowhere, which teaches
     * the human that something is lost and that their terminal does not answer.
     */
    private int $desplazamiento = 0;

    /** Rows the transcript can show right now — what a page step is worth. */
    private int $alturaTranscript = 0;

    /** Rows the whole conversation occupies, so the scroll knows where the top is. */
    private int $filasTotales = 0;

    public function __construct(private readonly AgentScreenLayout $layout)
    {
    }

    /** Start a new turn at the end of the conversation. */
    public function follow(): void
    {
        $this->desplazamiento = 0;
    }

    /** Return null for an unrelated key and false for a scroll already at the boundary. */
    public function scroll(string $key): ?bool
    {
        if ($this->alturaTranscript === 0) {
            return null;
        }

        $paso = max(1, $this->alturaTranscript - 1);
        $tope = max(0, $this->filasTotales - $this->alturaTranscript);

        return match ($key) {
            'up' => $this->desplazar(min($tope, $this->desplazamiento + 1)),
            'down' => $this->desplazar(max(0, $this->desplazamiento - 1)),
            'pageup' => $this->desplazar(min($tope, $this->desplazamiento + $paso)),
            'pagedown' => $this->desplazar(max(0, $this->desplazamiento - $paso)),
            'home' => $this->desplazar($tope),
            'end' => $this->desplazar(0),
            default => null,
        };
    }

    /**
     * Move the reading window, and report whether the key did anything at all.
     *
     * Returning false when nothing moved is what keeps the control honest: a scroll that swallows a
     * key at the top of the transcript looks exactly like one that works, and the human loses the
     * key without learning they are already at the edge.
     */
    private function desplazar(int $a): bool
    {
        if ($a === $this->desplazamiento) {
            return false;
        }

        $this->desplazamiento = $a;

        return true;
    }

    /**
     * Spend the available rows from the newest message back, scrolling whole message blocks.
     * Measure each block once, including those outside the visible window.
     *
     * @param list<array{quien: string, texto: string, voz?: string}> $turns
     * @param list<string>                                            $lands Lines of the proposed change, already formatted as literal text.
     *
     * @return list<TuiNode>
     */
    public function nodes(array $turns, array $lands, int $budget): array
    {
        $blocks = $this->blocks($turns, $lands);
        $this->alturaTranscript = $budget;
        $this->filasTotales = 0;
        foreach ($blocks as $block) {
            $this->filasTotales += $block->props['height'];
        }
        $this->desplazamiento = min($this->desplazamiento, max(0, $this->filasTotales - $budget));

        $above = $this->filasTotales;
        $below = 0;
        $visible = [];
        $remaining = $budget;
        foreach (array_reverse($blocks) as $node) {
            $height = (int) $node->props['height'];
            if ($below < $this->desplazamiento) {
                $below += $height;
                $above -= $height;
                continue;
            }

            // A long model answer still shows its ending, with the beginning reachable in the log.
            if ($visible === [] && $height > $budget && $node->type === 'markdown') {
                $visible[] = new TuiNode($node->id, $node->type, props: [
                    ...$node->props,
                    'height' => $budget,
                    'scrollToBottom' => true,
                ]);
                $above -= $height;
                break;
            }
            if ($height > $remaining) {
                break;
            }
            $remaining -= $height;
            $above -= $height;
            $visible[] = $node;
        }

        return [...$this->indicator($above, $below), ...array_reverse($visible)];
    }

    /**
     * Model output keeps its Markdown. Labels and system messages preserve literal characters.
     *
     * @param list<array{quien: string, texto: string, voz?: string}> $turns
     * @param list<string>                                            $lands
     *
     * @return list<TuiNode>
     */
    private function blocks(array $turns, array $lands): array
    {
        $blocks = [];
        foreach (\array_slice($turns, -6) as $i => $turn) {
            $voice = $turn['voz'] ?? ($turn['quien'] === 'tú' ? 'humano' : 'agente');
            if ($voice === 'agente') {
                $blocks[] = $this->measured(new TuiNode("turno:{$i}", 'markdown', props: [
                    'content' => $turn['texto'],
                    'wrap' => true,
                    'paddingX' => 2,
                ]));
                continue;
            }

            $mark = match ($voice) {
                'humano' => '› ',
                'sistema' => '■ ',
                default => '  ',
            };
            foreach (explode("\n", $turn['texto']) as $j => $line) {
                $blocks[] = $this->literal("turno:{$i}:{$j}", ($j === 0 ? $mark : '  ') . $line);
            }
        }
        foreach ($lands as $j => $line) {
            $blocks[] = $this->literal("lands:{$j}", ($j === 0 ? '■ ' : '  ') . $line);
        }

        return $blocks;
    }

    private function literal(string $id, string $text): TuiNode
    {
        return $this->measured(new TuiNode($id, 'text', props: ['text' => $text]));
    }

    private function measured(TuiNode $node): TuiNode
    {
        return new TuiNode($node->id, $node->type, props: [...$node->props, 'height' => $this->layout->heightOf($node)]);
    }

    /** @return list<TuiNode> */
    private function indicator(int $rowsAbove, int $rowsBelow): array
    {
        $hijos = [];
        if ($rowsAbove > 0 || $rowsBelow > 0) {
            $partes = [];
            if ($rowsAbove > 0) {
                $partes[] = sprintf('↑ %d renglón(es) más arriba', $rowsAbove);
            }
            if ($rowsBelow > 0) {
                $partes[] = sprintf('↓ %d más abajo', $rowsBelow);
            }
            $partes[] = $rowsBelow > 0 ? '[End] al final' : '[↑] subir';

            $hijos[] = new TuiNode('conv-arriba', 'text', props: [
                'text' => '  ' . implode(' · ', $partes),
                'height' => 1,
            ]);
        }

        return $hijos;
    }
}
