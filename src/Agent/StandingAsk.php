<?php

/**
 * This file is part of Milpa App Runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\Evidence;
use Milpa\Agent\Session;
use Milpa\EventStore\Event;

/**
 * What the human asked a session for, and whether it names a subject (greenhouse decisions/0496, 0522).
 *
 * The standing ask is the session's current goal (`session.started`, `session.goal_changed`) and the human's turns
 * since the last goal change. Naming is compared mechanically, never with a model: an identifier is named when the ask
 * carries it as a whole identifier, ignoring case (0496). The frontier asks it before it offers a grant; the
 * house asks it before an observation of itself may close a session.
 *
 * ── A ROUTE IS NAMED BY ITS PATH, OR BY ITS FIRST SEGMENT ───────────────────────────────────────
 *
 * `/blog` is named by an ask that writes `/blog` as a whole path (not `/blog` inside `/blogs` or `/blog/x`), or by
 * one that names `blog` as a whole identifier — «build the blog» names the blog's route the way it names the Blog
 * plugin. The root `/` has no segment, so only an ask that writes `/` by itself names it. Measured (greenhouse
 * evidence/1050): an empty plugin was registered, the house observed `GET /` → 200, and that observation closed a
 * session whose goal was «GET /blog».
 *
 * ── A ROUTE THE ASK WRITES IS THE ONLY ONE THAT CLOSES (greenhouse decisions/0555) ──────────────
 *
 * An explicit route is the method and a literal path, as HTTP writes them: `GET /blog`. When the ask writes one, the
 * words around it stop naming routes: only the paths it writes name a subject. Measured (evidence/1088): the goal said
 * «serves GET /blog … listing only published posts», `make crud` landed `/posts`, the word «posts» named it, and the
 * house verified the session on `/posts` while `/blog` answered 404. Only `GET` is read: it is the one method the
 * house requests to see a route served ({@see HouseRouteObserver}). A named route is one observation. ClosureVerdict
 * also checks for outstanding objectives when the ask lists several deliverables.
 */
final class StandingAsk
{
    /** `GET` as HTTP writes it, blanks, and a literal path: what {@see explicitRoutes()} reads. */
    private const EXPLICIT_ROUTE = '~(?<![A-Za-z0-9_])GET[ \t]+(/[A-Za-z0-9_{}%:\~./-]*)~u';

    private const ITEM = '/\A([ \t]*)((?:#{1,6}[ \t]+)?\d+[.)]|[-*+•])[ \t]+(\S.*)\z/u';
    private const NUMBERED = '/\A(#{1,6})?[ \t]*([0-9]+)([.)])\z/';
    private const BREAK_LINE = '/\A[ \t]*([-*_])(?:[ \t]*\1){2,}[ \t]*\z/';
    private const FENCE = '/\A[ \t]{0,3}(`{3,}|~{3,})[^`~]*\z/';

    private readonly string $text;

    /**
     * @param list<string>   $sources   Goal followed by the current human turns, each with its own list indentation.
     * @param list<string>   $updated   IDs changed under the current goal.
     * @param list<string>   $evidenced IDs receiving evidence under this goal.
     * @param list<Evidence> $evidence  Evidence records recorded under the current goal or post-closure turn.
     */
    private function __construct(
        private readonly array $sources,
        private readonly ?int $changedAt = null,
        private readonly array $updated = [],
        private readonly array $evidenced = [],
        private readonly ?string $initial = null,
        private readonly bool $goalChanged = false,
        private readonly array $evidence = [],
    ) {
        $this->text = implode("\n", $sources);
    }

    /**
     * The standing ask of a session, read from its own stream.
     *
     * @param list<Event> $events
     */
    public static function in(array $events): self
    {
        $types = array_column($events, 'type');
        $changes = array_keys($types, 'session.goal_changed', true);
        $last = end($changes);
        $slice = $last === false ? $events : \array_slice($events, $last + 1);
        $changedAt = $last === false ? null : $events[$last]->seq;
        $turns = $evidenced = $todos = $evidence = [];
        $closed = false;
        foreach ($slice as $index => $event) {
            if (self::closesWork($event)) {
                $closed = true;
            } elseif ($event->type === 'session.epilogue_reopened') {
                $closed = false;
            } elseif ($event->type === 'session.evidence_recorded') {
                $evidenced[] = $event->payload['todo'] ?? null;
                $evidence[] = Evidence::fromArray($event->payload);
            } elseif ($event->type === 'session.todo_changed') {
                $todos[] = $event->payload['id'] ?? null;
            } elseif (self::humanTurn($event)) {
                $content = $event->payload['content'];
                $turns[] = $content;
                $previous = $index > 0 ? $slice[$index - 1] : ($last === false ? null : $events[$last]);
                if ($closed && self::reopensWork($content, $previous)) {
                    $changedAt = $event->seq;
                    $evidenced = $todos = $evidence = [];
                    $closed = false;
                }
            }
        }

        return new self(
            [self::goalIn($events), ...$turns],
            $changedAt,
            array_values(array_filter($todos, 'is_string')),
            array_values(array_filter($evidenced, 'is_string')),
            \count($changes) === 1 ? self::preloaded($events, $types) : null,
            $last !== false,
            $evidence,
        );
    }

    private static function closesWork(Event $event): bool
    {
        // Read the epilogue event by literal type so the optional AI gateway probe is never loaded here.
        return $event->type === 'session.epilogue_opened'
            || ($event->type === ClosureVerdict::EVENT && ($event->payload['verified'] ?? null) === true);
    }

    private static function reopensWork(string $content, ?Event $previous): bool
    {
        if (trim($content) === '' || ClosedSessionDoor::isContinuation($content)) {
            return false;
        }
        $after = $previous?->payload['after'] ?? null;

        return !($previous?->type === HouseGoesOn::EVENT
            && ($previous->payload['by'] ?? null) === 'house'
            && \in_array($after, HouseGoesOn::AFTER, true)
            && $content === HouseGoesOn::notice($after));
    }

    private static function humanTurn(Event $event): bool
    {
        return $event->type === 'session.turn' && ($event->payload['role'] ?? null) === 'user' && \is_string($event->payload['content'] ?? null);
    }

    /**
     * @param list<Event>  $events
     * @param list<string> $types
     */
    private static function preloaded(array $events, array $types): ?string
    {
        $goal = $events[0]->payload['goal'] ?? null;

        return \is_string($goal) && array_intersect(['session.turn', 'session.epilogue_opened', ClosureVerdict::EVENT], $types) === [] ? $goal : null;
    }

    /**
     * Verified todo ids that belong to the current goal (all verified todos when the goal never changed).
     *
     * @param list<string> $verified
     *
     * @return list<string>
     */
    public function planned(array $verified): array
    {
        return $this->changedAt === null ? $verified : array_values(array_intersect($verified, $this->updated, $this->evidenced));
    }

    /**
     * Verifiable evidence recorded for `$todoId` under the current goal or post-closure turn.
     *
     * @return list<Evidence>
     */
    public function evidenceFor(Session $session, string $todoId): array
    {
        return $this->changedAt === null
            ? $session->evidenceFor($todoId)
            : array_values(array_filter(
                $this->evidence,
                static fn (Evidence $entry): bool => $entry->todo === $todoId && $entry->isVerifiable(),
            ));
    }

    /**
     * A completed plan needs evidence under this goal. Old completions remain in the ledger.
     *
     * @param list<string> $verified
     */
    public function hasPlan(array $verified): bool
    {
        return $this->planned($verified) !== [];
    }

    /** A current open card belongs to the plan before it can supply evidence (0509). */
    public function hasTodos(Session $session, bool $planned): bool
    {
        return $this->changedAt === null ? $session->todos !== []
            : $planned || array_intersect($this->updated, array_column($session->pendingTodos(), 'id')) !== [];
    }

    /**
     * A preloaded, evidenced record can be reread when a route constraint is merely removed
     * before the first user turn (0555). New words, a new route or another change need a new receipt.
     */
    public function accepts(int $observed, bool $recorded): bool
    {
        if ($this->changedAt === null || $observed > $this->changedAt) {
            return true;
        }
        return $recorded && $this->initial !== null && $this->explicitRoutes() === []
            && self::ofText($this->initial)->explicitRoutes() !== [] && $this->narrowed($this->initial);
    }

    /** The retained words must still occur in the original order, including repeated literals. */
    private function narrowed(string $initial): bool
    {
        $words = static fn (string $text): array => preg_split('/[^\pL\pN_]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $keep = $words($this->text);
        $index = 0;
        foreach ($words($initial) as $word) {
            if (($keep[$index] ?? null) === $word) {
                ++$index;
            }
        }

        return $index > 0 && $index === \count($keep);
    }

    /**
     * A standing ask already read as text — the goal and the human's turns, as {@see text()} returns them.
     */
    public static function ofText(string $text): self
    {
        return new self([$text]);
    }

    /**
     * The session's current goal: the last one it started with or changed to, or '' when it declares none.
     *
     * @param list<Event> $events
     */
    public static function goalIn(array $events): string
    {
        $goal = '';
        foreach ($events as $event) {
            if (\in_array($event->type, ['session.started', 'session.goal_changed'], true) && \is_string($event->payload['goal'] ?? null)) {
                $goal = $event->payload['goal'];
            }
        }

        return $goal;
    }

    /**
     * The ask as one text: the goal, then the human's turns, one per line.
     */
    public function text(): string
    {
        return $this->text;
    }

    /**
     * Whether the ask names this identifier as a whole identifier, ignoring case.
     *
     * Stricter than the `target_not_named` gate (decisions/0009), which only relaxes a question and so accepts a
     * substring: a grant is authority over one identifier, so «a plugin named Blog» names `Blog` and `blog`, but
     * neither `BlogPlugin` nor `log`. Ignoring case has a named cost: a common word of the goal names itself, so
     * that sentence also names `Plugin`.
     */
    public function namesIdentifier(string $identifier): bool
    {
        return $identifier !== ''
            && preg_match('/(?<![A-Za-z0-9_])' . preg_quote($identifier, '/') . '(?![A-Za-z0-9_])/iu', $this->text) === 1;
    }

    /**
     * The routes the ask writes explicitly — `GET` and a literal path — as it writes them, each once, in order.
     *
     * The path ends where its characters do, and a full stop that closes the sentence is not part of it: «serves
     * GET /blog.» writes `GET /blog`. A query string is not read. Lowercase «get /blog» is prose, not a route.
     *
     * @return list<string>
     */
    public function explicitRoutes(): array
    {
        return array_values($this->routesByPath());
    }

    /** @return array<array-key, string> Route text indexed by the same key used for subject lookup. */
    private function routesByPath(): array
    {
        preg_match_all(self::EXPLICIT_ROUTE, $this->text, $matches);
        $routes = [];
        foreach ($matches[1] as $path) {
            $path = rtrim($path, '.');
            $routes[self::pathKey($path)] ??= 'GET ' . ($path === '' ? '/' : $path);
        }

        return $routes;
    }

    /**
     * Read distinct top-level deliverables. The least indented items define the list level.
     * Keep the spelling of literals because route names can be case sensitive.
     *
     * @return list<string>
     */
    public function objectives(): array
    {
        $items = [];
        foreach ($this->sources as $index => $source) {
            array_push($items, ...self::items($source, $index === 0 && $this->goalChanged));
        }

        return array_values(array_unique($items));
    }

    /** @return list<string> */
    private static function items(string $text, bool $trimmed): array
    {
        $levels = [];
        $fence = null;
        $lines = preg_split('/\R/u', $text) ?: [];
        foreach ($lines as $line) {
            if ($fence !== null) {
                if (preg_match($fence, $line) === 1) {
                    $fence = null;
                }
            } elseif (preg_match(self::FENCE, $line, $marks) === 1) {
                $fence = '/\A[ \t]{0,3}' . $marks[1][0] . '{' . \strlen($marks[1]) . ',}[ \t]*\z/';
            } elseif (preg_match(self::ITEM, $line, $item) === 1 && preg_match(self::BREAK_LINE, $line) !== 1) {
                $levels[self::columns($item[1])][] = [$item[2], trim((string) preg_replace('/\s+/u', ' ', $item[3]))];
            }
        }

        return $levels === [] ? [] : self::topLevel($levels, $trimmed && preg_match(self::ITEM, $lines[0]) === 1);
    }

    /** Tab stops are four columns apart, including after a run of spaces. */
    private static function columns(string $indent): int
    {
        return array_reduce(str_split($indent), static fn (int $column, string $char): int =>
            $column + ($char === "\t" ? 4 - $column % 4 : 1), 0);
    }

    /**
     * SessionStore trims the goal's first line. A consecutive number at the same
     * heading depth can recover the missing indentation even after a colon.
     * Repeated numbers and indented sub-bullets belong to the parent.
     *
     * @param non-empty-array<int, non-empty-list<array{string, string}>> $levels
     *
     * @return list<string>
     */
    private static function topLevel(array $levels, bool $trimmed): array
    {
        ksort($levels);
        $top = array_shift($levels);
        $next = reset($levels);
        $continue = $trimmed && \count($top) === 1 && $next !== false && self::continues($top[0], $next[0][0]);

        return array_column($continue ? [...$top, ...$next] : $top, 1);
    }

    /** @param array{string, string} $first */
    private static function continues(array $first, string $next): bool
    {
        // Keep the additive "+" convention for a trimmed plus list without a parent label.
        return $first[0] === '+'
            ? $next === '+' && !str_ends_with($first[1], ':')
            : preg_match(self::NUMBERED, $first[0], $a) === 1 && preg_match(self::NUMBERED, $next, $b) === 1
                && $a[1] === $b[1] && $a[3] === $b[3] && (int) $b[2] === (int) $a[2] + 1;
    }

    /** Whether the request lists more than one independent deliverable. */
    public function hasMultipleObjectives(): bool
    {
        return \count($this->objectives()) >= 2;
    }

    /**
     * Whether the ask names the subject the house observed: a route (`/blog`) or a screen (`tasks`).
     *
     * When the ask writes explicit routes ({@see explicitRoutes()}), a subject is named only by being the path of one
     * of them — compared without the slashes at its ends, as the house records a route both ways (`blog`, `/blog`), and
     * ignoring case. Otherwise a route is named by its whole path, or by its first static segment named as an
     * identifier; a screen by its name as an identifier. Nothing else is read: not the prose around it, not the answer.
     */
    public function namesSubject(string $subject): bool
    {
        $explicit = $this->routesByPath();
        if ($explicit !== []) {
            return isset($explicit[self::pathKey($subject)]);
        }
        if (!str_starts_with($subject, '/')) {
            return $this->namesIdentifier($subject);
        }
        $path = rtrim($subject, '/');
        $path = $path === '' ? '/' : $path;
        if (preg_match('~(?<![A-Za-z0-9_./-])' . preg_quote($path, '~') . '(?![A-Za-z0-9_/-]|\.[A-Za-z0-9])~iu', $this->text) === 1) {
            return true;
        }
        $first = explode('/', ltrim($path, '/'))[0];

        return $first !== '' && !str_contains($first, '{') && $this->namesIdentifier($first);
    }

    /**
     * A path as two writings of it are compared: without the slashes at its ends, in lowercase.
     */
    private static function pathKey(string $path): string
    {
        return strtolower(trim($path, '/'));
    }
}
