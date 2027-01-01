<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\RouteFailureCause;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Support\BootCandidate;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/**
 * Ask one route and a bounded sequence of follow-up GETs through the same controller.
 *
 * @phpstan-type Request array{method: string, body: ?string, type: ?string, then: list<string>, headers: array<string, string>}
 *
 * @internal
 */
final readonly class TrialRouteObservation
{
    /** The methods `route:observe` requests with; any but GET only in a confined rehearsal (decisions/0549 §9). */
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** The most bytes a request `route:observe` makes may send. */
    private const BODY_MAX = 65536;

    /** The most GET paths observed after a request, in the same copy. */
    private const THEN_MAX = 4;

    private const NO_FRONT_CONTROLLER = 'this house has no front controller (public/index.php) to request a route through';

    public function __construct(private string $root, private HouseRouteObserver $observer)
    {
    }

    /** Only anonymous GETs reach the live controller. All other requests require a confined copy. */
    public function operation(): Operation
    {
        // THE HOUSE ASKED, WHEN THE RESIDENT WANTS TO KNOW (greenhouse decisions/0549). Measured on a copy of Rod's
        // first live run (t-0074, B-c): /blog answered 500, and the resident read its controller and wrote «GET /blog
        // → 200» — the house only requested a route when a promotion landed. A read in every sense the gate weighs:
        // it is a visitor's request through the house's own front controller, with nobody's credentials, so it needs
        // no consent and no signature. What it hands back is NOT a visitor's, though: the cause is for the agent only
        // (0506, 0539), so it carries the scopes of the readers of the agent's own receipts (`agent:result`) — the
        // seat holds `agent:read`, and no surface serves it to an anonymous caller without a policy judging them.
        //
        // A REQUEST THAT WRITES IS ONLY EVER A REHEARSAL'S (0549 §9). A POST on the live house would be a mutation
        // that no operation's judgment weighed; in a copy, confined so that nothing but the copy can be written, it is
        // the verification a POST route needs — and `then` reads, in that same copy, what it wrote.
        return new Operation(
            name: 'route:observe',
            description: 'Request a path of THIS HOUSE the way a browser does — anonymously, through its own front '
                . 'controller — and see what it answers: the status, an excerpt of the body and, on a 5xx or a request that '
                . 'died, the cause the house logged (never shown to visitors). This is how you confirm a route serves; reading '
                . 'its code does not tell you. Give a concrete path (/<path>, /<path>/7?page=2), never a pattern like /<path>/{id}. '
                . 'With `workspace`, it asks the house as that trial would leave it, or with `workspace: "house"` as it is now. '
                . 'A POST, PUT, PATCH or DELETE (with a `body`), and any request with `headers`, is observed ONLY with `workspace`, '
                . 'in a confined copy that is thrown away — it starts with an empty var/ and cannot read the house\'s secrets — and '
                . '`then` lists GET paths to observe in that same copy afterwards, to see what the request wrote. Read-only for the house.',
            handler: $this->observeRoute(...),
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => 'The path to request, starting with / — e.g. /<path>'],
                    'workspace' => ['type' => 'string', 'description' => 'A trial to ask instead of the house, or "house" for a copy of the house itself'],
                    'method' => ['type' => 'string', 'enum' => self::METHODS, 'description' => 'GET by default; any other only with workspace'],
                    'body' => ['type' => 'string', 'description' => 'What the request sends, at most ' . self::BODY_MAX . ' bytes; not on a GET'],
                    'content_type' => ['type' => 'string', 'description' => 'The body\'s type: application/json by default'],
                    'headers' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Headers of the request, '
                        . 'by name, only with workspace: {"<Name>": "<value>"}. Not a credential, host, framing or proxy header, nor one that rewrites the path or method; the paths of then get none'],
                    'then' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Up to ' . self::THEN_MAX
                        . ' GET paths observed after it, in the same copy (workspace only)'],
                    'excerpt' => ['type' => 'integer', 'description' => 'Bytes of each body to hand back: default '
                        . HouseRouteObserver::EXCERPT . ', at most ' . HouseRouteObserver::EXCERPT_MAX . ', 0 for none'],
                ],
                'required' => ['path'],
            ],
            mutating: false,
            scopes: ['agent:read', 'agent:answer'],
            effects: EffectProfile::readOnly(),
        );
    }

    /**
     * What the house — or the house as a trial would leave it — answers one request (decisions/0549).
     *
     * `ok: true` means the house was asked; what it answered, a 500 included, is the observation. In the house the
     * entry is the one a promotion records, so the derived closure reads it as the house's own (0487, 0494); asked
     * of a trial it is `environment: trial` and observes nothing about the house.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function observeRoute(array $input): array
    {
        $path = $input['path'] ?? null;
        if (self::pattern($path)) {
            return ['ok' => false, 'error' => "«{$path}» is a route's pattern, not a path of this house: give the value a visitor "
                . 'would — e.g. /<path>/1 for /<path>/{id}'];
        }
        if (!self::isPath($path)) {
            return ['ok' => false, 'error' => 'path must be a path of this house, starting with «/» — e.g. /<path> — with no scheme, '
                . 'host, fragment or spaces'];
        }
        $asked = self::request($path, $input);
        if (\is_string($asked)) {
            return ['ok' => false, 'error' => $asked];
        }
        $excerpt = \is_int($input['excerpt'] ?? null) ? $input['excerpt'] : HouseRouteObserver::EXCERPT;
        $id = \is_string($input['workspace'] ?? null) ? $input['workspace'] : '';

        return $id === '' ? $this->live($path, $excerpt, $asked) : $this->rehearse($id, $path, $excerpt, $asked);
    }

    /**
     * @param Request $request
     *
     * @return array<string, mixed>
     */
    private function live(string $path, int $excerpt, array $request): array
    {
        $method = $request['method'];
        return match (true) {
            $method !== 'GET' || $request['then'] !== [] =>
                ['ok' => false, 'error' => "a {$method} is observed only in a rehearsal (`workspace`): on the live house it would "
                    . 'write without the judgment of the operation that writes. Give the trial to ask, or workspace="house" for a copy '
                    . 'of the house as it is, or promote and observe with GET'],
            $request['headers'] !== [] =>
                ['ok' => false, 'error' => 'headers travel only in a rehearsal (`workspace`): the live house is asked as an anonymous '
                    . 'visitor asks it. Give the trial to ask, or workspace="house" for a copy of the house as it is'],
            !$this->serves() => ['ok' => false, 'error' => self::NO_FRONT_CONTROLLER],
            default => self::observedRoute([$this->observer->observeRoute($this->root, $path, $excerpt)], null),
        };
    }

    /**
     * @param Request $request
     *
     * @return array<string, mixed>
     */
    private function rehearse(string $id, string $path, int $excerpt, array $request): array
    {
        ['method' => $method, 'body' => $body, 'type' => $type, 'then' => $then, 'headers' => $headers] = $request;
        $house = $id === TrialWorkspace::HOUSE;
        $ws = $house || str_contains($id, '/') || str_contains($id, '\\') || str_contains($id, '..') ? null : TrialWorkspace::open($this->root, $id);
        if (!$house && $ws === null) {
            return ['ok' => false, 'error' => "no trial «{$id}» to observe"];
        }
        if ($house && !$this->serves()) {
            return ['ok' => false, 'error' => self::NO_FRONT_CONTROLLER];
        }
        // A request that may write runs where nothing but its copy can be written: the copy LINKS the house's vendor/ and
        // secrets, and a write through a link would land in the live house (decisions/0549 §9).
        // …and every request in a rehearsal runs confined, a GET too: the copy carries code nobody applied yet, and it is
        // never run as a plain process of the house (greenhouse decisions/0626).
        if (!$this->observer->confines()) {
            return ['ok' => false, 'error' => "a {$method} in a rehearsal is observed only where its copy can be confined, and this host cannot "
                . 'confine one (bubblewrap with a user namespace, as the trials use); ' . ($house ? '' : 'promote and ') . 'observe the house with GET'];
        }
        // The house AS THE TRIAL WOULD LEAVE IT, built beside it — the trial's own copy has no vendor/ to boot with. The
        // house asked for itself is that same copy with nothing written over it.
        $files = $ws === null ? ['writes' => [], 'deletes' => []] : self::filesOf($ws);
        if (is_string($files)) {
            return ['ok' => false, 'error' => $files];
        }
        $candidate = BootCandidate::of($this->root, $files['writes'], $files['deletes']);
        try {
            $seen = [$this->observer->observeRoute($candidate->path, $path, $excerpt, $method, $body, $type, true, $this->root, $headers)];
            foreach ($then as $next) {
                $seen[] = $this->observer->observeRoute($candidate->path, $next, $excerpt, 'GET', null, null, true, $this->root);
            }
        } finally {
            $candidate->remove();
        }

        return self::observedRoute($seen, $id);
    }

    /**
     * What a trial writes and deletes — or, as text, why no copy can be built from it.
     *
     * @return array{writes: array<string, string>, deletes: list<string>}|string
     */
    private static function filesOf(TrialWorkspace $ws): array|string
    {
        // A LINK IN A TRIAL IS NEVER READ THROUGH (greenhouse decisions/0632): the copy is built from the trial's own
        // bytes only. A promotion refuses a link too.
        $links = $ws->links();
        if ($links !== []) {
            return 'this trial holds a symbolic link (' . implode(', ', array_map(static fn (string $l): string => var_export($l, true), $links))
                . '), and a copy of the house never carries what a link points at: write the file itself in the trial';
        }
        $files = TrialPromotionPlan::read($ws, $ws->diff());

        return is_string($files) ? "the trial changed while its copy was being built ('{$files}'): observe it again once it is still" : $files;
    }

    /** Whether there is anything here to request a route through. */
    private function serves(): bool
    {
        return is_file($this->root . '/public/index.php') && is_file($this->root . '/vendor/autoload.php');
    }

    /** @phpstan-assert-if-true =string $path */
    private static function pattern(mixed $path): bool
    {
        return is_string($path) && strpbrk($path, '{}') !== false;
    }

    /** @phpstan-assert-if-true =string $path */
    private static function isPath(mixed $path): bool
    {
        return \is_string($path) && \strlen($path) <= 2048 && preg_match('~\A/(?!/)[^\s#{}\x00-\x1f\x7f]*\z~', $path) === 1;
    }

    /**
     * A form from the contract must never be requested as a literal path (decisions/0594).
     *
     * @param array<string, mixed> $input
     *
     * @return Request|string
     */
    private static function request(string $path, array $input): array|string
    {
        foreach ([$path, ...(\is_array($input['then'] ?? null) ? array_filter($input['then'], '\is_string') : [])] as $asked) {
            if (preg_match('/<[^<>\s]+>/', $asked, $form) === 1) {
                return "«{$asked}» is the form the contract shows, not a path of this house: write the path "
                    . "itself where «{$form[0]}» is";
            }
        }
        $method = strtoupper(\is_string($input['method'] ?? null) ? $input['method'] : 'GET');
        $headers = ObservedRequestHeaders::read($input['headers'] ?? null);

        return match (true) {
            !\in_array($method, self::METHODS, true) => 'method must be one of ' . implode(', ', self::METHODS),
            \is_string($headers) => $headers,
            default => self::body($method, $input, $headers),
        };
    }

    /**
     * @param array<string, mixed>  $input
     * @param array<string, string> $headers
     *
     * @return Request|string
     */
    private static function body(string $method, array $input, array $headers): array|string
    {
        $body = $input['body'] ?? null;

        return match (true) {
            $body !== null && !is_string($body) => 'body must be a string',
            $body !== null && $method === 'GET' => 'a GET carries no body: give method POST, PUT, PATCH or DELETE',
            $body !== null && strlen($body) > self::BODY_MAX => 'body must be at most ' . self::BODY_MAX . ' bytes',
            default => self::sent($method, $body, $input['content_type'] ?? null, $input['then'] ?? [], $headers),
        };
    }

    /**
     * @param array<string, string> $headers
     *
     * @return Request|string
     */
    private static function sent(string $method, ?string $body, mixed $type, mixed $then, array $headers): array|string
    {
        if ($type !== null && (!\is_string($type) || preg_match('~\A[\w.+-]+/[\w.+-]+(?:;[^\x00-\x1f\x7f]*)?\z~', $type) !== 1)) {
            return 'content_type must be a media type, e.g. application/json';
        }
        if (!\is_array($then) || !array_is_list($then) || \count($then) > self::THEN_MAX || array_filter($then, static fn (mixed $p): bool => !self::isPath($p)) !== []) {
            return 'then must be a list of at most ' . self::THEN_MAX . ' GET paths of this house, e.g. ["/<path>"]';
        }

        /** @var list<string> $then */
        return ['method' => $method, 'body' => $body, 'type' => $type ?? ($body !== null ? 'application/json' : null), 'then' => $then, 'headers' => $headers];
    }

    /**
     * Render the same route and cause in a promotion note or a detailed request report.
     *
     * @param array<string, mixed> $entry
     */
    public static function answer(array $entry, bool $detailed = false): string
    {
        $status = is_int($entry['status'] ?? null) ? $entry['status'] : null;
        $missing = $detailed ? 'nothing (' . (string) ($entry['error'] ?? 'no status') . ')' : 'nothing';

        return $entry['route'] . ' answered ' . ($status === null ? $missing : 'HTTP ' . $status)
            . self::cause($entry['cause'] ?? null, $status >= 500 || ($detailed ? $status === null : isset($entry['error'])));
    }

    /** Only a complete cause can be rendered as a diagnostic. */
    private static function cause(mixed $cause, bool $failed): string
    {
        return is_array($cause) && is_string($cause['message'] ?? null) && is_string($cause['at'] ?? null)
            ? ' — ' . RouteFailureCause::oneLine([
                'message' => $cause['message'],
                'at' => $cause['at'],
                ...(is_string($cause['class'] ?? null) ? ['class' => $cause['class']] : []),
            ])
            : ($failed ? ' (the house logged no cause this observer could read)' : '');
    }

    /**
     * @param array{entry: array<string, mixed>, excerpt: ?string, truncated: int} $one
     *
     * @return array{excerpt?: string, truncated?: int}
     */
    private static function excerpt(array $one): array
    {
        return [
            ...($one['excerpt'] !== null ? ['excerpt' => $one['excerpt']] : []),
            ...($one['truncated'] > 0 ? ['truncated' => $one['truncated']] : []),
        ];
    }

    /**
     * What to do about a 405, in place of asking the same again (getmilpa/framework#290): the methods the path takes,
     * and the arguments that rehearse one of them.
     *
     * @param string  $route     the request that was refused, as its entry names it: «GET /<path>»
     * @param ?string $allow     the methods the answer named, as its entry carries them
     * @param ?string $workspace the rehearsal that answered, or null when the house itself did
     */
    public static function refusedMethod(string $route, ?string $allow, ?string $workspace = null): string
    {
        [$asked, $path] = explode(' ', $route, 2);
        $where = $workspace === null ? 'workspace="house" (or a trial)' : 'workspace="' . $workspace . '"';
        if ($allow === null) {
            return "{$path} takes no {$asked}. route:observe sends GET unless told otherwise: for another method, pass method (POST, PUT, "
                . "PATCH or DELETE) and {$where}, plus body and headers if the route reads them.";
        }
        $takes = "{$path} takes no {$asked} (Allow: {$allow})";
        $method = current(array_diff(array_intersect(explode(', ', $allow), self::METHODS), [$asked]));

        return $method === false
            ? $takes . ', and route:observe sends only ' . implode(', ', self::METHODS) . '.'
            : "{$takes}. To rehearse one it takes, call route:observe with method=\"{$method}\" and {$where}"
                . ($method === 'GET' ? '.' : ', plus body and headers if it reads them.');
    }

    /**
     * The result of `route:observe`: the entries under `observed`, the first excerpt beside them, one sentence each.
     *
     * @param non-empty-list<array{entry: array<string, mixed>, excerpt: ?string, truncated: int}> $seen
     *
     * @return array<string, mixed>
     */
    private static function observedRoute(array $seen, ?string $workspace): array
    {
        $said = [];
        $guarded = '';
        $refused = [];
        $htmlNotes = '';
        foreach ($seen as $i => $one) {
            if ($workspace !== null) {
                $seen[$i]['entry']['environment'] = ['kind' => 'trial', 'workspace' => $workspace];
            }
            $said[] = self::answer($one['entry'], true);
            $status = $one['entry']['status'] ?? null;
            if (is_int($status) && (in_array($status, [401, 403], true) || ($status >= 300 && $status < 400))) {
                $guarded = ' A route that asks who you are answers an anonymous visitor this way: nobody\'s credentials travel.';
            }
            if ($status === 405) {
                $refused[$one['entry']['route']] = ' ' . self::refusedMethod($one['entry']['route'], $one['entry']['allow'] ?? null, $workspace);
            }
            $htmlNotes .= self::htmlNote($one['entry']);
        }
        $who = $workspace === null
            ? 'Requested in this house'
            : 'Requested in a copy of this house as ' . ($workspace === TrialWorkspace::HOUSE ? 'it is now' : "trial «{$workspace}» would leave it")
                . ' — not the house itself, and thrown away after';
        $after = array_map(static fn (array $one): array => ['route' => $one['entry']['route']]
            + self::excerpt($one), array_slice($seen, 1));

        return [
            'ok' => true,
            'observed' => array_column($seen, 'entry'),
            ...self::excerpt($seen[0]),
            ...($after !== [] ? ['then' => $after] : []),
            'note' => implode('; then ', $said) . '. ' . $who . ', through its front controller, as an anonymous visitor.' . $guarded . implode('', $refused) . $htmlNotes,
        ];
    }

    /**
     * Concise factual HTML diagnostics when a served HTML page has 0 focusable elements or inline styles/scripts.
     *
     * @param array<string, mixed> $entry
     */
    private static function htmlNote(array $entry): string
    {
        $html = $entry['html'] ?? null;
        if (
            !\is_array($html)
            || !\is_int($html['focusable_elements'] ?? null)
            || !\is_int($html['inline_styles'] ?? null)
            || !\is_int($html['inline_scripts'] ?? null)
        ) {
            return '';
        }

        $focusable = $html['focusable_elements'];
        $styles = $html['inline_styles'];
        $scripts = $html['inline_scripts'];
        if ($focusable > 0 && $styles === 0 && $scripts === 0) {
            return '';
        }

        $subject = \is_string($entry['subject'] ?? null) ? $entry['subject'] : (string) ($entry['route'] ?? '');
        $notes = '';
        if ($focusable === 0) {
            $notes .= " HTML check on {$subject}: 0 keyboard-focusable elements (Tab cannot focus any element — add a link, button, or control).";
        }
        if ($styles > 0 || $scripts > 0) {
            $parts = [];
            if ($styles > 0) {
                $parts[] = $styles . ' inline ' . ($styles === 1 ? 'style' : 'styles');
            }
            if ($scripts > 0) {
                $parts[] = $scripts . ' inline ' . ($scripts === 1 ? 'script' : 'scripts');
            }
            $notes .= " HTML check on {$subject}: " . implode(' and ', $parts) . " (blocked by strict Content-Security-Policy without 'unsafe-inline').";
        }

        return $notes;
    }
}
