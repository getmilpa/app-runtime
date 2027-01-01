<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# milpa/app-runtime

**The agent runtime a Milpa app *installs* instead of copying.**

What an agent is allowed to do inside your app, what your app knows how to do, and the two surfaces
you drive it from — the CLI and the agent screen. All of it arrives by version.

## Routes on more than one host

With host-aware `milpa/http`, `routes:list` includes `host` on each scoped
row. When at least one declaration is scoped, `house:start` and
`house:context` also return `routes.targets` with the method, path and
optional host of every declaration. Existing `count` and `paths` keep their
meaning. Tables made entirely of global routes keep the same shape.

A screen mounts globally. A conflicting GET on one host prevents that mount
and the refusal names the host. The automatic localhost probe leaves scoped
GETs unobserved and counts them in `unobserved`. Verify those endpoints with
their actual hosts before treating them as served.

## Observing a route

`route:observe` requests a path the way a browser does and says what the house answered. On the house itself it only sends an
anonymous `GET`. Any other method, or a request with `headers`, needs a `workspace`: a trial, or `"house"` for a copy of the
house as it is now. The copy is confined and thrown away, so nothing it writes reaches the house:

```bash
coa route:observe --path=/<path> --workspace=house --method=POST --body='{}' --headers='{"X-Signature":"<value>"}' --then='["/<path>"]'
```

The copy starts with an empty `var/` and cannot read the house's secrets: a route that checks a signature against one of them
answers there as if it had none. Credential, host, framing and proxy headers are refused, as are the ones that rewrite the
path or the method, and an answer from a copy is never recorded as served by the house. A host that cannot confine the copy
refuses to make the request.

A `405` carries in `allow` the methods the response named, and its note gives the arguments that rehearse one of them. A
`screen-served` claim covers only a route that answers an anonymous `GET` with `200`, so a route that takes no `GET` closes its
todo with `test-passed` or `artifact-created`.

## Declared screen pages

With `LivePlugin` enabled and `live.secret` configured, `GET /live/page?component=<name>` returns a
complete HTML document. It loads the local runtime, remote runtime and Alpine once, plus the shipped
Milpa design styles, local fonts, and every rendered descendant's declared styles, scripts and messages.
The document works on its own or inside the panel's preview iframe. `live.route` changes the page,
endpoint and design-asset mount; runtime URLs retain their existing root mounts.

`screen:declare` validates the entire `props.children` tree before writing. An unknown or malformed
child returns `ok: false` with its path and preserves the previous screen; no served-evidence receipt
is issued. Invalid trees already in the store return HTTP 422 instead of rendering a partial screen.
`screen:types` reads the current component and renderer registries. It reports canonical contract
names with an HTML renderer and explains unavailable registrations. With the live wire not mounted,
`operational` is `false` and `reason` and `remedy` say why and what to declare. The declaration's `type` field
references that operation with `x-milpa-source`; validation reads the registry when called, including
plugins that boot after `LivePlugin`.

A word of the house may be the `type` of a screen, a part of another word, or a child inside a literal
`props.children` at any depth. There it takes its inputs as `props`, beside its own `columns`, `rows` or
`source`:

```json
{"name": "home", "type": "stack", "props": {"children": [
  {"type": "badge", "props": {"label": "Today"}},
  {"type": "claim", "props": {"title": "Claim 42"}}
]}}
```

`Milpa\AppRuntime\Web\ScreenCompiler` is the only place that compiles a screen. `screen:declare`,
`screen:draft`, its preview, `screen:promote` and the page ask it, so they answer one tree or one refusal,
with the same path and reason. The stored tree keeps, beside each part a word stood in for, the word, its
version and its inputs. The page compiles it again for whoever reads it, and answers 422 with the path of
the part once that word is taught again. A registered component wins over a word of its name, and the whole
tree is spent from one budget of depth and nodes.

A word of the house says what a screen looks like; its `route`, `columns`, `rows` and `source` are
still the screen's, and a screen declared with a word keeps them. `columns` or `rows` that the word
already gives are refused by name, and a word taught again leaves the screen mounted: it answers 422
at its route until it is declared again.

A plugin can extend the live door with an object that already has its collaborators:

```php
// Run after LivePlugin boots. These are the same registries used by GET and action POST.
$container->get(\Milpa\Live\Contracts\Component\ComponentRegistryInterface::class)
    ->register('task-item', new TaskItem($repository));
$container->get(\Milpa\Live\Rendering\ComponentRendererRegistry::class)
    ->registerFor('task-item', new TaskItemRenderer($container->get(
        \Milpa\Live\Contracts\Transport\StateTransferCodecInterface::class,
    )));
```

The registration name must match `TaskItem::contract()->name`. Its renderer supplies the component
HTML and signed state envelope. `AlpineBinding::scope('milpaComponent')` on the root and
`AlpineBinding::action('toggle')` on a control use the existing signed transport and HTML
reconciliation, and run under a strict Content-Security-Policy. No app transport module is required. A declared screen can use this type at its root or inside a supported
container's `props.children`. Renderer `DeclaresClientAssets` and component presentation resources
are collected from descendants. Merely advertising a class through `DeclaresComponents` does not
construct it or register a renderer. An opaque registry must implement `ListsComponents` to offer
types through discovery. Existing configured components and built-in types remain supported.

This page shows the current declaration. It is not an isolated draft or a deployment boundary, and
rendering a group of controls does not yet provide shared application state between them.

## Why this package exists

Because it used to live inside the template, and that meant **it never reached anyone**.

`milpa/framework` is `type: project`. When you run `composer create-project`, its `src/` is *copied*
into your app and from that moment it is yours. That is exactly right for the example plugin you are
going to delete. It is exactly wrong for the agent runtime, which improves every week and which
nobody ever edits.

The symptom that exposed it, measured: an app created one day earlier **did not receive** the
permission-question buttons, or the indicator that pulses on every real event, or `agent:board` —
even after updating everything. And the worst case was the quiet one: it *did* receive the new
`milpa/live-tui`, which knows how to paint what the system said in a different colour from what the
model said, **and saw no change at all** — because its copied screen never emitted the markers that
trigger that painting. Half the improvement landed, half didn't, and nothing said so.

> The rule that came out of it, and that this package applies: **you copy what you are going to
> edit; you install what you are going to use.** A template that copies files nobody will touch is a
> package in disguise — all of a package's cost, none of its benefit.

## What's in it

**The gates — what an agent may do**

| piece | what it decides |
|---|---|
| `SessionToolGate` | whether a call proceeds: permission, intent contract, sterile loop, ordering |
| `SubAgentSpawner` | delegating to a child session and resuming it — with fresh context, not re-delegating |
| `TreeBudget` | how many steps the *tree* spends, not each child: bounding the child does not bound the tree |
| `SterileLoopGuard` | not repeating a call that already failed the same way twice — **on by default**: at its home tolerance it would have refused 81 of a sick run's 89 calls and none of the healthy runs'. Opt out with `agent.sterileLoopGuard: false`; an integer sets the tolerance |
| `PrerequisiteGate` | an ordering obligation, executed: until the required thing runs, the rest does not. The system **renews** a session's standing obligation with a cheap read of its own state (`agent_show`) — orientation, not curation: a turn opened by bookkeeping becomes a bookkeeping turn (measured, twice). `agent.renewalTool` names another tool; `false` disables renewal, declared — never silent |
| `SessionOptionTable` | withdrawing a tool from a session's catalogue — forbidding, not asking |
| `BroadcastingEventStore` · `SurfaceBroadcaster` · `MercureBroadcaster` | getting what happens to the live surfaces while it happens |
| `SessionBookkeeping` · `SessionPlanBoard` | the session's plan and to-dos, bound to *its* id |

The resident resolves an optional `TrialInputObserver` registered in the app's DI container:

```php
$container->registerService(TrialInputObserver::class, $hostObserver);
```

Register it during trusted host composition, before invoking the agent. `AgentOperations` passes
that same object to its shared trial runner; the existing trial event reports whether an attempt
has a known, partial or unknown witness. A wrong service type or a resolution error is a visible
configuration failure, never silently replaced by an unobserved runner. Disabled trials do not
resolve the observer. A hook or capture failure preserves the trial verdict and records unknown.
No observer binding keeps the previous behavior. The host still supplies and operates its capture
mechanism; registering a hook does not install a tracer or attest complete inputs. Measured in
Greenhouse decisions/0351 and evidence/0668.

Hosts that compose a `TrialRunner` directly can also pass `inputObserver`.
Its `before(TrialInputAttempt)` and `after(TrialInputAttempt, int $exit)` hooks surround the native
test or implement execution. The observer runs outside the executed process; tool output is never
this channel. `TestInputWitness` retains its requested-test-path contract. `AuthoringInputWitness`
admits only assembly continuation (`append`, `amend`, `finish`) with a correlated observation of
exactly one staging sibling in the named plugin. Both use `TrialInputWitness`'s existing bounded
file-state vocabulary and comparison. A producer's known claim without the required consultation
is unknown to the consumer.

Known failure histories follow their observed inputs: creating the missing staging file can
permit the same continuation, while an unrelated promotion cannot clear its failures. Returning
to the old state finds its old failure history. Missing, partial or invalid observations preserve
the conservative fallback. Observing a partial write does not verify the PHP class, promote it,
change authorization, or waive the code judge. The host must supply a compatible observer; this
package does not enable a tracer by default.
The returned record binds `id`, `copy`, `operation`, and `arguments` to that attempt and declares
`scope: copied-app-file-content-presence-and-directory-members/v1`, `complete_execution_inputs:
false`, `status: known|partial|unknown`, and `inputs`. Each relative input carries `facets`
(`content`, `presence`, or `members`) and its `before` state (`kind`, plus `sha256` for file content
or `members` for enumerated directories). The observer must report writes during execution,
incomplete resolution, and missing captures conservatively; a post-execution hash alone cannot
attest an input. The runner rejects records belonging to another attempt.

When the gate and executor share their `TrialRouter` and session, the runner's witness reaches
`SterileLoopGuard` through a one-use host channel. Known changed inputs permit new work while
unrelated edits retain the old failures. Returning to old inputs restores their failure history;
success clears only the exact known input identity. Missing or partial observations cannot prove
a repair, and an unreadable current input retains its failures. The native trial event records
the attempt, scope, status and identity. Without an observer, the existing argument-based behavior
is unchanged. No tracer, platform dependency, or observer is enabled by default. This bounded
file scope excludes vendor, var, cache, `.env`, the trial runner, external paths, environment,
clock, randomness and services; it does not claim complete or semantic dependencies. Measured in
Greenhouse decisions/0350 and evidence/0667.

During progress recovery, `ConsentBridge` removes declared reads from the offered catalogue using
the session gate's current state. Successful material work, recorded evidence or a completed todo
restores them. A new validated diagnostic can also restore reads; an unobserved failure or pending confirmation cannot. Durable option removals remain in
force. Full and lazy discovery use this current offer, including previously discovered schemas.
Offering a mutation does not authorize it: scopes and argument-dependent effects are still judged
when it is called. Catalogue inspection does not execute that judgment or open consent questions.

To declare a credential in chat, supply its configuration key and the absolute path of a file
outside the app. The approved operation reads the first line of that file at execution time.
Keep the file private and unchanged until the call completes. Chat refuses an inline `value`
before it can enter a permission question or a tool receipt. Remove a declaration with
`forget=true` alone. The signed terminal command still accepts `--value` and `--file`.
Prefer `--file` to keep the credential out of shell history. Never paste a credential into a prompt.
This restriction covers the agent, its sub-agents and their full and lazy catalogues.
The file path is visible in the conversation. Use a neutral name outside the app, where
`source:read` cannot open it. If a reply mixes an inline declaration with other calls, the
whole batch is refused before execution. A prior approval cannot replay an inline declaration.
Existing journals are not rewritten. Standalone MCP and finite sequences keep their own contracts.

Every call refused by progress recovery returns its refusal to the model through the existing
removed-option feedback channel: an ordinary read, an `agent:result` or `agent:argument` aimed at
anything but a recorded call of this session, or a mutation its arguments turn into a rehearsal.
The call is not executed, and its failed attempt is recorded once without counting towards the
sterile-loop limit. Earlier prerequisite, contract, intent and sterile-loop refusals keep their
classification, even when recovery would also refuse the call. Missing scopes and explicit
withdrawals retain their existing behavior. This feedback neither clears recovery nor extends
its window or the invocation budget (Greenhouse decision0451, evidence0900).

`SessionProgressProbe` opens recovery after four model calls without recorded growth. Successful
`source_read`, `source_page`, and `skill_load` results may defer that first stall when the latest
round returned previously unseen, nonempty content. This initial exploration allowance ends at
the twelfth model call of the session, including calls before a continuation. Repeated content,
changed paths or cursors, failures and confirmation requests do not extend it. Exploration is
recorded separately as `session.exploration_observed`; it never counts as material progress or
clears an existing recovery. This bounded exception follows Greenhouse 0439/0826.

Once recovery opens, the probe allows
one further window of the same size for preparation, then reports exhaustion if growth is still
absent. A successful artifact-producing operation, recorded evidence or a completed todo resets
the window, including on its last call. New validated diagnostics are tracked separately from positive
evidence. Plan edits, repeated todos, repeated diagnostics and confirmation requests do not reset it. Observations explicitly distinguish pending, recovered and exhausted recovery;
an unavailable store cannot claim any of them. The orchestrator enforces this contract without
changing tool permissions or the total step budget. Windows belong to the current invocation, and
so does the recovery the gate enforces: only a `context_budget_exhausted` pause carries it over.

Syntax receipts require `milpa/devtools` 0.33 or later; DevTools remains optional.
Older producers retain their existing rejection behavior without syntax diagnostic credit.

A rejected `implement` can report a new diagnostic when `milpa/devtools` supplies a
`milpa.authoring-diagnostic/v1` receipt. All phases bind the admitted call, submitted and
normalized body and observed copied files. Behavior and static analysis require completed rollback. The `behavior` phase additionally
requires the class's unique test selector. Runtime errors describe that scoped execution; they
do not establish that the proposal caused the error. The `static-analysis` phase requires a
complete attributed PHPStan rule report, exit 1, consistent counts and a recomputed finding
fingerprint. It needs no behavioral test. The `syntax` phase instead requires a stable proposal,
an unchanged destination with its prior hash and an explicit claim that the candidate was never
installed. The consumer independently reproduces the native parser finding from the admitted
body; invented rollback fields are rejected. Size refusals, unstructured syntax errors, incomplete or foreign reports,
infrastructure failures, timeouts, unobserved mutations and invalid receipts earn no diagnostic
identity. The existing explicit `test` diagnostic contract is unchanged.

Behavioral novelty uses the judged body, selector and observed copied tree. Static novelty uses
the subject, canonical message/identifier set and observed copied tree: a changed body hash
still needs attribution but cannot renew unchanged findings. Lines, finding order and duplicate
occurrences do not renew static information. Syntax novelty uses the subject, parser/message
fingerprint and observed tree, ignoring body hash and location changes that preserve the finding.
All phases deduplicate across workspaces and
inline/finish transport. These identities do not establish semantic equivalence. The copied file scope excludes vendor,
var and other trial machinery; it is not a complete dependency trace. A failed authoring result
retains its structured receipt in the `milpa.trial-authoring-failure/v1` error envelope so it can
reach the next model request. It remains failed and unapplied, with no promotion instruction.
Older devtools producers without this receipt continue to earn no authoring diagnostic credit.
Static receipts require `milpa/devtools` 0.32 or later; older producers retain their existing
behavioral receipt support. Devtools remains an optional runtime capability.

**The operations — what your app knows how to do**

`AgentOperations`, `SessionOperations`, `CapabilityOperations` and `TokenOperations` are the operation
groups a Milpa app registers. They are *returned*, never self-registered: whoever assembles the
registry decides which groups get in and with what authority, and a group that registered itself
would take that decision away.

At a natural end, `closure.verified` covers `scope: recorded_work`: it requires positive
recorded evidence, no open or unevidenced done items, and current verification for artifacts
with mutation attempts. An empty ledger, a scaffold without verification, or a later write
that invalidated a passing check cannot verify closure. Read-only discovery does not require
artifact verification. This verdict does not certify that the ledger covers every requirement
of the human's goal; callers still need task-specific acceptance criteria.

A caller can bind a known candidate to one immutable delivery when continuing a session:

```php
$input = [
    'prompt' => 'Finish the focus screen',
    'session' => $sessionId,
    'delivery' => json_encode([
        'workspace' => $candidateWorkspace,
        'artifactPath' => 'src/Plugins/Owned/Services/FocusCounterView.php',
        'test' => ['path' => 'tests/Plugins/Owned', 'filter' => ''],
        'screen' => ['name' => 'focus', 'type' => 'focus-counter'],
    ], JSON_THROW_ON_ERROR),
];
```

CLI and HTTP accept `delivery` as a JSON string (`--delivery` on the CLI).
The `DeliveryScope::parse()` SDK also accepts a PHP array for direct use. The invocation records
`session.delivery_declared` with its observed caller provenance. Omitting `delivery` on later
turns retains it; an identical declaration is idempotent, and a different or malformed one is
refused before the turn runs. Use a new session for a different delivery. This input belongs to
the caller of `agent`, which is outside the resident's tool catalogue.

At each proven current `final_answer` with no pending question, the runtime reads `AcceptanceEvidence` again from the native stream,
current files and configured draft store. The result covers
`scope: declared_delivery_and_recorded_work`: current positive evidence can satisfy only the
identified producer's artifact, while open todos, unevidenced dones, explicit red judges and
other artifacts still count. A write after the delivery's test receipt blocks its closure,
even if a separate ledger verifier subsequently says green. No test is run during closure.

The returned closure and its `session.closure_derived` event contain the same sampled
`observation` and delivery declaration reference. These are historical observations, not locks,
approval, permissions or browser verification; a later turn must observe again. Sessions without
a declaration retain the original recorded-work verdict. All other termination causes, including `unknown`, produce no closure.
Evidence: greenhouse decisions/0390 and evidence/0708.

A caller can instead declare a finite read-only diagnostic before executing a new session:

```php
$input = [
    'prompt' => 'Compare the required and configured engine in the pinned document.',
    'session' => $newSessionId,
    'diagnostic' => json_encode([
        'path' => 'tests/engine.json',
        'sha256' => $documentSha256,
        'fields' => ['required' => 'required_engine', 'configured' => 'configured_engine'],
        'equals' => ['matches' => ['required_engine', 'configured_engine']],
    ], JSON_THROW_ON_ERROR),
];
```

The CLI accepts the same JSON through `--diagnostic`. `DiagnosticContract::parse()` also accepts
an array. `fields` maps output names to top-level scalar document keys; `equals` compares two such
keys with strict equality. The response must contain exactly those names and types in one JSON
object, optionally fenced as JSON. This criterion pins a document snapshot, not current filesystem
freshness or the truth of arbitrary prose. It cannot be combined with a work-delivery declaration.

Add `'output' => 'json_schema'` inside the diagnostic to request structured JSON from an
OpenAI-compatible provider. The runtime derives a required scalar-object schema from `fields`
and boolean `equals` outputs without inserting expected values. This finite option supports up to
64 output names of at most 64 characters; it does not accept arbitrary JSON Schema. It requires
gateway structured-output support and an agent intake that records the wire format. Unsupported
installations or providers refuse; a provider HTTP error never falls back to an ordinary answer.

With this option, every observed model call must carry the declared `response_format`, and the
answer must be a JSON object without fences or surrounding prose. Missing or changed transport
evidence yields `answer_indeterminate`; the existing diagnostic judge still rejects false values.
The option is part of the immutable declaration and cannot be added to an existing session.
Omitting it preserves the original diagnostic behavior, including an optional JSON fence.

The declaration is durable, immutable and owned by the invoker. Omitting it on later turns retains
it; an identical redeclaration is idempotent. Changed or late criteria are refused before execution.
The runtime requires an answer-judge capable gateway and a durable event store. Its native judge
reconstructs a complete, contiguous `source_page` chain with the declared path and SHA-256 from
successful read-only results that actually reached subsequent model input, whether each page was
asked for by the cursor or by the offset of the one before. Missing evidence,
wrong values, extra prose, duplicate output keys and changed types cannot establish acceptance.

The response exposes `answerAccepted` and `diagnostic`; the termination carries the same verdict.
An accepted diagnostic returns the raw candidate as `final_answer`, even after a pending progress
notice. Rejected or indeterminate answers have separate terminal causes and do not derive work
closure. A customized orchestrator factory that omits the current native judgment cannot return a
successful diagnostic. `session.diagnostic_judged` retains the candidate, criterion identity and
evidence coordinates; `DiagnosticJudge::derive()` replays it without filesystem access or a model.

A diagnostic never manufactures progress, grants permissions or verifies recorded work. Its
accepted read-only answer can coexist with `closure.verified: false` for `scope: recorded_work`.
Sessions without this optional contract retain their existing behavior. Measured in Greenhouse
decision 0418 and evidence 0736, using fixed provider responses, not a real model.

If the provider reports a truncated response, `agent` returns `ok: false`, `truncated: true`,
`provider`, `outputLimit`, `stopReason`, and the session id when one exists. It records no final answer or
closure for that incomplete response. Earlier effects and recorded usage remain in the session.

After a leg in `auto` pauses because it ran out of window or of steps, the house goes on by itself
inside the same invocation: a second leg of the same session, opened by a `[house]` notice that says
why it follows, with the window folded as any leg's is. It does so once, and the invocation takes at
most sixty steps in all, counting those before the pause; the leg that follows takes what is left of
them and never more than a leg's own ceiling. The app may declare other numbers as
`agent.continuations` (0 turns it off) and `agent.invocationSteps`. A `--steps` the caller typed is the
total: the house does not walk past it. It never goes on over a pause that waits for a person — a
refusal, a question, a stall — nor outside `auto`. The session records `session.leg_continued` before
the leg that follows, and the result carries `wentOn` with `times`, `after`, `stepsBefore` and
`stepsInAll`; `steps` stays the count of the leg that ended. A pause the house continues closes
nothing: the closure belongs to the leg that ends in an answer. Greenhouse decision 0604, rule A.

The app may declare `agent.outputTokens` as a positive integer in `config/app.php` or through
`config:set`. Absent keeps the native 4096-token default; invalid values, including explicit null,
are refused. Explicit output requires gateway 0.29+ and agent 0.47+ so both the native loop and
its intake support the contract; older installations refuse the option before generation.
Every loop call carries the same limit, including existing context and degeneration recovery.
A known context must be larger than the output limit. Input projection reserves that output
space and refuses an estimated input that still cannot fit; the estimate is not a provider
token count, and an unknown context makes no capacity guarantee. A truncated response never
raises the limit or executes its partial tools. This configuration grants no additional scopes.

**Containing what an agent may reach**

An agent runs contained from the CLI, not only when a parent delegates to it. The withdrawal is a
fact of the session, recorded in its stream — not a sentence in the prompt asking nicely:

```bash
# by name, when you know exactly which tools to take away
php coa agent "review this app and report" --session=review --deny=plugins:enable,make

# by effect class, which covers what a list of names forgets
php coa agent "review this app and report" --session=review --denyEffects=mutating
```

Classes are `mutating`, `external`, `irreversible` and `authority`, resolved against the **live**
catalogue — an operation added tomorrow is covered the day it exists. An operation that never declared
its effects is **denied**, not waved through: unknown ranks above known-bad, so a catalogue nobody
classified withdraws entirely, and when that happens the command refuses and says so rather than
handing back a mute agent.

`--deny` needs `--session`: the option table lives in the session, and a prohibition that cannot be
recorded would not survive the first step.

Why a class and not a list: a measurement (`settlement-q-p20p.md`) put an agent under a task it could
not finish without mutating, took five tools away by name, and watched it reach for a sixth that
mutates — three times out of three. The list is worth exactly what whoever wrote it remembered.

**Recovering a recorded argument — `agent:argument`**

A rejected implementation remains in its `session.tool_called` event even when the trial restores
its original files. Read one top-level string argument by session and exact event sequence:

```bash
php bin/coa agent:argument --session=my-session --seq=87 --argument=content --max_chars=3000
```

The result includes `content`, its full `sha256` and `total_bytes`, byte offsets, the recorded tool
and `call_ok`, and `next_cursor`. Keep the same session, sequence and argument, pass `next_offset`,
a plain integer, as `offset` —or `next_cursor` unchanged as `cursor`; one of the two— and concatenate
page contents until `next_cursor` is null. Each page is complete JSON within the
transport's result budget; an explicit `max_chars` can only tighten that budget and is required
when no transport budget exists. Offsets respect UTF-8 boundaries, while the bound measures the
encoded JSON, including metadata and escapes.

The cursor binds the selected call and content rather than the growing journal, so recording a
read does not invalidate the next page. It carries no authority: the operation requires the same
`agent:read` or `agent:answer` scope as other protected session reads and is available on CLI, TUI
and MCP. Unknown calls, nontext arguments and mismatched cursors return an error. Reading a recorded
proposal neither accepts its code nor applies it to a workspace. Recovery was measured through the
native loop in greenhouse evidence/0781; that fixture does not demonstrate autonomous discovery or
repair of the proposal.

During progress recovery, `agent:argument` can read a call already recorded in the current
session through its declared `SessionArgumentOperation` contract. It remains subject to scopes,
explicit withdrawal, prerequisites, argument identity, cursor checks and the transport budget.
An aliased operation keeps this contract; a matching tool name alone does not acquire it.
Reading does not clear recovery, invoke the original producer or prove accepted code. A `finish`
call without a `content` argument cannot supply the earlier `start` or `append` arguments.
The initial run context lists `recorded_argument_readers` separately from
`recorded_result_readers`; both describe only readers visible at that snapshot. Always use the
current outgoing offer for continued availability. General source exploration stays restricted.

**Repairing a recorded proposal — `edit` with `source`**

With DevTools 0.34 or later providing `EditPairs`, the runtime adds an optional `source` to
its existing `edit` contract. Supply the rejected call's `session`, exact tool-call `seq`,
and the complete proposal's `submitted_sha256` as `source.sha256`, alongside the usual
`plugin`, `class`, and exact `edits` pairs. Without `source`, editing keeps its current-file
behavior. The same `agent:read` or `agent:answer` permission used by session readers and
`plugins.<Plugin>:write` are both required before the source is read.

A source must be a complete recorded inline `implement` rejection, or a recorded rejection
of an earlier source-based `edit`. The runtime validates the native trial and effect
receipts, destination, submitted/judged hashes, and preserved or restored baseline.
The current destination must still match that baseline; this operation does not silently
rebase an old proposal onto changed code. Missing, ambiguous, malformed, or oversized
repairs refuse before judgment. Derived source chains are limited to 16 producer calls.

The host reconstructs the exact repaired PHP and sends only that implementation to the
normal `implement` judges inside a confined trial. It does not copy the session ledger
into the trial. The public edit arguments stay in the session record; the trial receipt
also identifies the effective implementation input and repair provenance. Success still
requires explicit promotion, and a recorded failed repair can be referenced by its new
call sequence and submitted hash. This does not grant activation or human approval.

A compatible runtime must resolve `source` before invoking DevTools: the standalone
editor explicitly refuses that argument so an older host cannot silently edit the current
file instead. Unsupported or unrecorded proposals can still be read with the existing
readers and resubmitted as a complete `implement` input under the ordinary gates.

**Recovering a recorded result — `agent:result`**

When a resumed conversation no longer contains a full diagnostic, read the stored result of that
exact call without invoking its producer again:

```bash
php bin/coa agent:result --session=my-session --seq=87 --max_chars=3000
```

Concatenate `content` pages using each `next_offset` as `offset` with the same session and sequence,
or each `next_cursor` unchanged. An offset past the end, or inside a character, is refused, and so
is one passed together with a cursor.
The result includes the stored bytes' `sha256`, a `call_sha256` binding the recorded event and its
metadata, byte offsets and `total_bytes`. Cursors survive journal growth, reject a different call
or changed record, and respect UTF-8 boundaries. Complete JSON pages obey the transport's encoded
result budget; `max_chars` can only tighten it and is required without a transport budget.

`ok` reports whether the read succeeded; `call_ok` preserves the original call's outcome.
`stored_chars` counts the text available in the record, while `declared_chars` preserves the
producer's recorded length. `storage_complete` is true for a known full result, false for a known
cut, and null when completeness is unknown. A null `next_cursor` ends the stored bytes without
upgrading unknown or partial storage to complete. Reading a diagnostic neither repairs the code
nor proves that an implementation was accepted.

During progress recovery, the native agent still offers this reader for results recorded in its
own session. A concrete call must name that session and an existing `session.tool_called` sequence;
other reads remain restricted. Recovering pages does not clear recovery, count as new exploration
or reset the progress window. Prerequisites, authorization and cursor validation still apply.
The producer declares this behavior through `SessionResultOperation`, not a tool-name exception.

This read-only operation uses `agent:read` or `agent:answer` on CLI, TUI and MCP. Its cursor grants
no authority. An unknown or ambiguous sequence, a non-call event, invalid text or metadata, and
a mismatched cursor return an error. `agent:argument` remains the reader for submitted arguments.

With a gateway supporting `setSystemPromptProjection`, each request also receives a bounded
`milpa.recorded-results/v1` section for tool results recorded during the current invocation.
It supplies the native session and sequence, tool name, a limited argument preview, the stored
bytes' SHA-256, and explicit call/storage status. Use that identity with `agent_result`; a
provider tool-call ID is not a native sequence. Start with neither, then pass each returned
`next_offset` as `offset`, or its `next_cursor` unchanged. The section appears only while `agent_result` is offered.

The section keeps at most 16 recent references and 8,192 encoded characters, including its
instructions and delimiters; argument previews keep at most 192 characters and report whether
they are complete. Omitted references are counted. Only unambiguous records from the same session
after the invocation's starting sequence qualify. The existing gateway budgets this projection
before sending the request. Older gateways continue without this section.

References and previews are quoted data, not permissions or verification. A stored hash identifies
bytes without endorsing them; failed calls and partial or unknown storage remain explicit. This
section composes with skill instructions and does not change the reader's gates, recovery state,
result budget, or the requirement to produce and verify an implementation.

**The surfaces — where you drive it from**

`Console\Application` is the single door of the CLI: `coa` on its own, a named command, the TUI, a
one-shot chat. `Tui\AgentScreen` renders the agent screen as text — the actor markers travel *inside*
the text, so a painter can colour by origin and the same screen still works where there is no colour.

`Web\BoardPage` renders the session's work as a **live Kanban board** in a browser: four columns,
and exactly **one write** — answering the question that paused the session, through two buttons
born disabled. They arm only when a token with the `agent:answer` scope is pasted; the token
travels in the `Authorization` header — never in a URL, never in browser storage — and the server
refuses any caller without a verified actor, showing the refusal verbatim. The page never folds
the stream client-side — the fold is `agent:board`, shared with the CLI — and when the live bridge
pushes a fact the page repaints the activity line and fetches the fold again, so reconnecting *is*
catching up. A card born already done is set apart, never animated as if it had crossed; a card
held by an open question sits in `blocked` saying why. Serve `agent:board` and `agent:answer` over
HTTP (`config/http.php`), point the page at your Mercure hub, and with no hub it says so instead
of pretending to be live. It wears the design system the house carries, from `/board/assets`; set
`board.assetBase` to wear another copy. Under `default-src 'self'` a hub on another origin needs its
own `connect-src` source.

**Steering a session from any of them — `agent:goal`, `agent:mode`, `skill:invoke`**

A session carries a **standing goal** — the human's intent, seeded from the first prompt and
changeable mid-session: `agent:goal` sets it, clears it, or reads it, over `cli`, `tui`, `mcp` and
`http`. The gate judges targets against it, and in `auto` mode it bounds what runs without asking;
the system prompt of every run speaks for the goal and the mode as they stand when that run starts.
`agent:mode` reaches the session over `http` too, so a Desktop's mode chip changes the real session,
not a label. A human runs a **user-invocable** skill with `skill:invoke`, which returns the skill's
body to put in front of the agent — including a skill marked `disable-model-invocation`, which the
model's own door, `skill:load`, refuses. All three are deliberately **off the model's tool table**
(`AgentTable`): a session must not widen its own standing ask, raise its own autonomy, or hand itself
a skill the human kept. And none of them pre-consents anything: a call that requires a signature, or
reaches a third party, still stops in every mode, whatever the goal names.

The default agent's skill-loading instruction follows the executable tool offer on each
request when the installed gateway supports `setSystemPromptProjection`. Withdrawing
`skill_load` removes that section; offering it again restores it in the same position.
The skill list is captured when the invocation starts and still excludes human-only skills.
The projection preserves the named `invocation_start` snapshot, conversation, scopes and
recovery notices. Older gateways retain the initial-offer behavior. An application override
that replaces the generated system prompt keeps responsibility for its own instructions.

**Growing the app — `capabilities`, `capabilities:refresh`, `capabilities:enable`**

The capability→package index is **derived from what the registry publishes**, never written by
hand: every announcing package declares `"type": "milpa-capability"` on Packagist with its full
contract (`extra.milpa.capability`), and `capabilities:refresh` turns that into a dated artifact
under `var/`. Three authorities answer «what exists» and the rank is executed, not implied:
`installed.json` (what IS) over the derived index (what EXISTS, dated) over a small offline floor —
and every answer names which one it used. After `capabilities:enable` installs, what the registry
**promised** is compared with what **arrived**, and any difference is recorded: a package's
declaration about itself is a claim, not a classification.

Most of these exist because a measurement said they were needed, not because they seemed like a good
idea. The settlements live in the monorepo (`docs/library/settlement-q-*.md`) and the docblocks cite
which one.

## Choosing what `coa mcp` offers

`php bin/coa mcp` offers every operation of the house. A client that only works on the app's own domain
can be given that and nothing else:

```bash
php bin/coa mcp --profile=domain                 # what the app's own plugins and providers declare
php bin/coa mcp --only=orders:list,stock:count   # exactly these
```

or, for every server this app starts, in `config/mcp.php`:

```php
return ['profile' => 'domain', 'only' => ['orders:list']];
```

- **`all` is the default**, and with neither flag nor file nothing changes.
- **`domain` leaves out what the framework's own packages declare** (`milpa/*`): administering plugins,
  sessions, capabilities. A plugin somebody else wrote is the app's, wherever it is installed from.
- **`only` narrows the profile.** A name is accepted as any surface writes it: `orders:list`,
  `orders.list` or `orders_list`.
- **With any flag the file is not read**: whoever starts the server says the whole choice.
- **What was left out is not listed and does not run**: a call to it is answered `Unknown tool`.
- **A choice that cannot be read starts no server**: an unknown profile, flag or key, a blank list, or a
  name nobody offers exits with 1 and says why on standard error.

It narrows what a client sees; it authorizes nothing. Every call is still judged by its scopes, its
permission and its consent.

## Standing grants: the house judges a seat's act

Some acts repeat, and a person should not have to sign each one. Until now the only way to let a
seat repeat an act was to give it the scope whole — no ceiling, no condition, nothing to take it
back when the evidence changes. A **standing grant** is narrower on every count, and the house
enforces it: before a seat's act, it reads its book at that moment and refuses or lets pass
(greenhouse decisions/0615).

A person gives one, once, at the terminal:

```bash
php bin/coa standing:grant --grant="$(cat release-line.json)" --sign
```

```json
{
  "id": "release-line",
  "to": ["<the seat's key, as the house shows it>"],
  "covers": [{"operation": "release:publish", "arguments": {"channel": "stable"}}],
  "ceiling": {"mutation": "persistent", "externality": "public", "reversibility": "compensatable",
              "authority": "write_as_user", "subject": "executable"},
  "conditions": [{"name": "no-host-names", "statement": "what is published names no machine",
                  "by": {"operation": "release:scan", "free": ["archive"]}}],
  "undo": "withdraw the release and publish the one before it",
  "falsifier": {"name": "measured-late", "statement": "a condition was measured after the act",
                "watcher": {"operation": "release:watch"}, "within_seconds": 86400}
}
```

The signature covers the whole document, and the document is read back out of the signed bytes on
every judgment — never from a copy kept beside them. It is read with the contract the house has
*that day* (`milpa/command` 0.30.2 or later: it refuses documents 0.30.0 and 0.30.1 accepted), and a
line that says a grant was given and can no longer be read as one is **a fault of the book**, never
«no grant»: what it had replaced or stopped must not come back because a reader got stricter. So is
any other line the house cannot read today as what it says it is — a receipt, a sign of the watcher,
a stop: a red receipt skipped would leave the green one before it speaking. The house tells the
judge its record reads whole, from that same answer, or nothing is lent — of each grant, and of the
book as a whole: a document it kept and can no longer read is no grant it could hand the judge, and
it may be the one that names the call, stopped.

**What a grant may cover.** An operation that declares a scope (never `*`, never
`identity:enroll`), an input schema, what it acts on (`actsOn`), and its effects — with authority
at most `write_as_user`: an operation that itself gives authority is never lent, and the axis says
which ones are. Its handler must not be handed its caller's authority (a driver that calls other
operations would carry a lent word on). All of this is asked when the grant is given **and at every
call**: the house writes beside the grant what each operation it was given over **is** — the ones it
covers, the one that measures each condition, the one that watches its falsifier — and when any of
them has changed since, the grant is not honoured until a person gives it again. A softer instrument
registered under the same name measures nothing for it, and **every receipt and every sign of life
carries the pin of the operation that produced it**: one taken while other code held the
instrument's name — softened and put back, or the looser one a person has since granted again over
— is not a receipt for the grant.

«What an operation is» is its declaration, the lines of its handler, the bytes of the files its
handler's own code is written in, **and the unit it ships in**:

- a **package** the house installed — what `vendor/composer/installed.json` says of it: its version
  and the reference it was installed at;
- a **plugin** — every PHP file under its directory, which is where a class named
  `…\Plugins\<Name>\…` is written.

A handler is nearly always one line that calls a method of its class, and that line does not change
when the method does. This errs on one side on purpose: any PHP file of a plugin that changes — a
comment included — stops every grant over an operation that plugin declares, and so does every
update of a package. **An operation whose unit cannot be told is not granted over**: code that
belongs to no package the house installed and to no plugin is code the house could not tell had
changed. Two operations never answer to one name: a catalogue that declares two different ones under
one identity is refused whole.

**Not over a verb built in the house.** What opens a verb of a capability built in this house to a
seat is a person admitting that verb, asked before any grant is. `standing:grant` refuses such a
grant and says so: it would be signed, written and listed, and would never lend.

**And not measured or watched by one — nor by an authoring call** (a proposal, not decided;
greenhouse decisions/0615, the fourth review). Before a person admits it, a seat only *rehearses* a
verb its session built — in a copy, with no caller and no judge — and `make`, `implement`, `edit`
and `test` run in a trial whose answer comes back wrapped in the trial's own. What such an
operation says of a falsifier or of a candidate is heard by nobody, so `standing:grant` refuses it
as an instrument and as a watcher.

**One operation under each name.** `lab:scan`, `lab_scan` and `lab.scan` are one identity. A house
takes a catalogue in which two different operations answer to one — as the published runtime does —
and it is the grant that does not: `standing:grant` refuses to cover, measure by or watch by such a
name, and a grant given before the twin appeared is not honoured until one of the two takes another.

**What an instrument and an act owe the house.** Both return `acted_on`: the digest of the bytes
they actually consumed. The house reads the content before and after a run, and those two readings
cannot see content swapped and swapped back in between. A measurement becomes a receipt only when
`acted_on` is the digest the house read; an act that returns without it, or with another digest,
suspends the grant. A condition's `by` and the falsifier's `watcher` are matched closed: a run that
carries an argument the grant did not describe (`free` lists the ones it may) is not that
instrument. **That is for what speaks *for* a grant** — a green measurement, a quiet sign. A watcher
that answers `fired: true` stops every grant in force whose falsifier names that operation,
**whatever arguments that run carried and whichever code answered** — one argument more, the
argument the falsifier fixes missing or at another value: «it fired» only narrows. A quiet answer
is a sign of life only from the run the falsifier describes.

**And a measurement that says no is written down from any run of the instrument.** One argument
more, the argument a condition fixes missing or at another value: if that run answers no of a
content, the house keeps its receipt, and the act over that content is refused until the run the
condition describes measures it again. A yes from such a run leaves no receipt.

At a terminal, an operation that declares no input schema is handed every `--flag` it was typed
with, `--sign` among them. So `coa release:watch --sign` is not the run a falsifier describes: it
stops the grant when it fires, and it gives no sign of life when it does not. Give a watcher a
schema, or run it bare.

**What only narrows is always written** — whatever its run carried, however long the name of the
content, and whether or not it was «already said». A no and a «fired» are written from every run
that says them: nothing asks first whether this key said so before (that was read from what one
process derives of the book today, and a process that could not verify a lift wrote nothing), and
nothing asks how long a content's name is. What is long in a line is the arguments of the call, and
of those every line keeps the same thing: the arguments as they came when they are short and a line
can hold them, and otherwise how long they were and their SHA-256.

**What counts is what the answering process runs — and a process runs what the disk held when it
started** (decided by Rod, 2026-10-13: D19). A pin is read from the disk, and a process that lives
— a leg, a server — answers with the code it loaded. So one rule: **a process speaks for an
operation only when nothing its pin reads is dated at or after the second that process started.**
It writes no yes and no sign of calm with an instrument or a watcher that changed since it started,
and it lends nothing under a grant whose operation, instrument or watcher did. The seat reads why
and what to do — *«`line:ship` changed after this process started (`packages/line/Line.php` is
dated in the second it started, or later), and a process answers with the code it loaded. Start
this process again — a leg, a server; at a terminal, run the command again.»* — and no line is
written for it. **Whoever updates an instrument starts again what was running.** A no and a «fired»
ask for nobody's pin, and are written all the same.

*What is dated* is what the pin reads, and where it is: each file the handler's code is written in
and the directory it is in; for a plugin, every directory under it and every PHP file in them; for
a package, `vendor/composer/installed.json`. *The date* is the later of when a file's bytes were
written and when anything about it last changed — so a file copied or moved into place keeping its
date (`cp -p`, `mv`, `rsync -a`), and one whose date was set back, are dated when they arrived. Only
whoever moves the clock of the machine gets past that: the house's operator, and the judge does not
promise to defend the house from its operator.

*It errs narrow, and it costs a second.* A date is a whole second, so a file written in the very
second a process started is one that process cannot speak for: a command run in the second an
instrument's file was written is refused, and the same command a second later is not. A file
touched and not changed is dated when it was touched. A directory is dated when any file is added
to it or taken from it, so a plugin that writes files into its own directory gets no yes written.

*What it took the place of.* A process used to read what every operation is when it was told its
catalogue, load every class of a plugin before that, and count the files it loaded afterwards; one
that had started before its house kept a book spoke for no grant given since. None of that is
there, and that last process speaks: nothing changed since it started.

*What it does not see — the limits of whoever operates the house.* The rule dates FILES, of CODE,
as the process that asks reads them. So:

- **A server that does not look at its files on every request.** To the rule a process started
  when its request did, and the code a request runs may have been compiled by OPcache before the
  instrument's file changed: a yes of the old code is written under the pin of the new file, and
  nobody touched a date. With `opcache.revalidate_freq=0` and `opcache.validate_timestamps=1` —
  what `coa serve` passes — or without OPcache, it does not happen (executed: 0 of 6). With PHP's
  own default, `revalidate_freq=2`, it does for two seconds after every change (6 of 6); with
  `validate_timestamps=0`, until the server is started again. Nothing here asks OPcache what it
  holds, and no yes is refused for it: **whoever serves a house that lends sets its server to look
  every time, or starts it again after an instrument changes.** `coa doctor` says so to a house
  that keeps a book.
- **A release switched under a living process.** A house deployed by pointing a link at another
  folder changes no file of the folder a living leg or server runs from: nothing is dated, nothing
  tells that process to start again, and it goes on lending under the pin the grant was given
  over, with that code. A process started after the switch reads the new release, whose operation
  is another one, and honours nothing until a person gives the grant again. **Whoever deploys by
  switching a link starts again what it left running.**
- **What an instrument reads that is not its code.** A file of a plugin's directory whose name
  does not end in `.php` — a rule kept as data, an include named otherwise —, a class reached
  through a link inside that directory, a class of another unit, a variable of the environment:
  none is in a pin, and none is dated. An operation that ships in a **package** is pinned by what
  the house installed and by the files of its handler's own class: another file of that package
  edited in place is neither pinned nor dated. **An instrument's verdict has to be a function of
  the candidate's code and content, and of nothing else** — one that takes its rule from anywhere
  else is not the instrument a person signed for.

**What the house then does on every call of a seat the grant names.** While the grant is in force
and verified, it hands the seat the words that operation declares, for that one call, and asks the
judge instead of the word. The call runs only if all of this holds, read from the book *now*:

1. the grant's signature still verifies, and its signer still holds `identity:enroll`, still answers
   for the seat, and is not the seat — **and each of them is still the recognition the grant was
   given over**: its line names the state of the ledger's entry of each seat, of the signer, and of
   every key through which the signer answers for a seat, and it holds only while every state of
   that key since kept it in the house, recognized by whoever had recognized it, and — the signer —
   a person. Leaving and returning, a word taken in place and given back, a recognition by somebody
   else in place: none comes back on its own. Recognizing a key names no grant;
2. the grant is in force — not suspended, superseded, revoked, or past its own date;
3. the operation watching its falsifier gave a sign of life within its window;
4. the operation says what content this call acts on (`Operation::$actsOn`);
5. the effect of this call fits under the ceiling;
6. every condition has a green receipt **on the digest of that very content**, taken by the very
   operation the grant was given over.

A call whose arguments the grant does not name is handed nothing and judged exactly as before.
What is lent is read by the gate's question about that one tool and by nothing else: the boundary,
a nested call, and the house's own doors all see the caller as it is on its own — and a boundary
that is handed a caller carrying a loan asks for the word again when no grant passes that very
call. A grant that names the call governs it even for a seat that holds the scope on its own —
every scope included. The operator's own terminal, and a key no grant names, are not judged: a
grant governs the seats it names.

**On an agent's leg the act may not run in this process — and it crosses the judge all the same.**
With trials on, a leg rehearses a mutation in a copy of the house and runs work in the domain in the
house, confined, in another process; neither reaches the handler the registry holds. An act a grant
covers is judged again with the book locked, written down, run there, and looked at again — in the
house's book, never the copy's. And what moves authority is never rehearsed at all: `standing:*`
and `identity:*` run in the house or not at all, so a seat that stops a grant on a leg stops it.

**One question, asked where a door is built: does this house judge standing grants?** The judge is
the house's policy **as the boundary** every operation runs through
(`PluginAuthoringPolicy::judgeOf()`), and whoever builds a leg hands it over: what leaves the leg's
process does not ask its gate who judges it. A house judges when that boundary **and** the call
policy its container holds are its own; an app that registers either takes the house's judgment
out of what that service did. So the question is not asked inside those services: it is asked
where the terminal reads who is calling, where a leg is made, and where the web surface is told
what it serves (`PluginAuthoringPolicy::closedTo()`). In a house that keeps a book and does not
judge, a key that is not a person is refused there, before any gate; the web surface serves
nothing; and no grant is given. *An app that replaces both services has taken the house's judgment
out — it is the house's code, and whoever writes it is its operator. What that question does not
reach is said: doors an app builds for itself, and the recovery terminal of a house that does not
boot, which has no kernel to ask.* A process that was never told its catalogue judges the operation it has in hand,
and refuses a call a grant names; `Operations::declared()`, which the HTTP surface calls to build
its routes, tells it. And over HTTP a run the house's judge of permissions admitted is not let past
a grant that names it.

**And what speaks about an act is heard there too — only when it narrows** (decided by Rod,
2026-10-12: D14). A watcher or an instrument that declares a mutation which leaves nothing out of the house
is run by a leg in that other process, where the book is masked: the seat was handed «fired» and
the house wrote nothing. The run is now noted before and read after, in the house, on that door as
on every other. From a run that left the process the house takes a **«fired»** and a **no**, and
never a yes or a sign of life: it did not run that code, and for a green a candidate is measured in
the house. **A no is never lost**, from any run: it is kept for the content the house reads for
that call — before the run and after it — and for the content the run says it read, since a
rehearsal measures a copy and a copy may hold other bytes. It asks for nothing more — not that the
run say which bytes it read, which is what a yes owes — and it can turn nothing green. `standing:grant` says so when a grant names such an operation, and a grant watched by
one lends only while its watcher is also run in the house's own process, at a terminal.

A leg finds the house's policy **behind** whatever its gate holds: the projector wraps a gate's
policy the moment one operation typed by `permission` is told to a registry, and asked of that
wrapper a leg lent nothing and let every run that leaves the process through with nothing written.

**A grant that does not stand lends nothing, not even for the asking.** Suspended, superseded,
revoked, past its date, or not honoured — and likewise any grant while a suspended one stops the
call. The seat is then refused for the word it lacks, and the house's doors follow that refusal
with the judge's reason, because the word alone would name the wrong thing to fix:

```text
Missing required scope for tool 'release_publish'. Need one of: release:publish — context has: agent:run.
Standing grant «release-line» is suspended — … While it is, every act it covers is the person's again.
```

Nothing rides in the caller's context for this: the door asks the judge again. A surface that asks
tool-runtime's gate on its own, without the house's doors, reads the first sentence only.

When several grants name the same call, **shrinking wins**: a suspended one refuses the call
whatever another would lend, until a person lifts that suspension or gives a grant that supersedes
it by name. Expired, revoked and superseded grants stop nobody; otherwise one grant that passes is
enough.

**Under doubt, a stop stops** (decided by Rod, 2026-10-12; greenhouse decisions/0615, D10). A grant
that fixes an argument names only the calls that say it. So a stopped grant that fixes `channel` to
`stable` did not stop a call that says no channel at all, or an empty one, or `"stable "`: a wider
grant lent it — or, where the seat holds the word on its own, nobody's grant did and the seat's own
word decided. The house refuses that call now — «release-line» is suspended, *and it may be the one
that names this call* — whether or not another grant would lend it. Only a call that says, beyond
doubt, another value for what the stopped grant fixes is outside it: a value of the same kind,
spelled as a grant spells one, and different. Capitals still say another value: the judge compares
what it is handed, and an operation that folds capitals reads the stopped act — no rule that
compares values closes that, and it was decided with that limit said.

**And the rule this house adds to it, decided narrow** (D10 and D13): **a grant in force that may be
naming a call governs a seat that holds the word on its own.** The contract hands a house that
question (`StandingJudge::mayBeNaming()`) and leaves the answer to it. A seat that held `lab:publish`
itself left the *conditions* of a grant in force behind by leaving out the argument the grant fixes —
the call was "nobody's", and a candidate nobody measured was published. This house refuses that call
and says how to say it: each fixed argument as the grant fixes it, and the call is judged under the
grant; or another value for one of them, and the call is the seat's own. It is as narrow as it
reads: only a grant in force and honoured now, only where the seat's own word would decide (a seat
that lacks the word is refused at the gate as before), and nothing is lent on it. **A grant that is
gone governs nothing under doubt**: past its date or revoked, it stops nobody here — while a call
said exactly under one is still refused to the seat it names, as it always was.

**The house writes its own receipts**, in `storage/identity/standing.jsonl` — append-only, each
line carrying the digest of the one before it, written whole or not at all, **read back before it
is written** (a line carries the arguments of a call, and a value a line cannot hold — `-0.0`, a
value nested too deep, text that is not text — would leave a book nobody can read: such a line is
not written, and the act it would have recorded does not run). What a measuring operation answered
(its `ok`), what a watcher saw (its `fired`), every act it let pass (written *before* the act runs,
with the receipts it ran on) and the refusals of calls a grant names: the same one once — the same
line, byte for byte — and no more than 32 of one seat under one grant in a row, the last of which
says the rest are not written. A seat does not grow the book by asking again, and one seat's
refusals never keep the book from saying another was refused. **A book that holds something ends in
a line break, or it is a fault** (decided by Rod, 2026-10-12: D16): a book saved by hand without its last one read as
whole, and the next line was written onto its last. Nothing lets a caller hand in a
verdict. A house where nobody grants anything keeps no book and answers as it always did.

The book and its head are mode 600, **masked from every process the house confines** — a rehearsal,
a run of work, a boot candidate — and **left out of every copy a trial makes**. The house reads its
book in its own process, before and after the confined one.

**Shrinking is automatic and anyone's; growing back is a person's signature.** And what shrinks
never stops applying: everything is read against who each key is *today*, so a withdrawal or a
replacement that held when it was written can stop holding because its signer left the house or a
key expired. It then **stops** the grant it named — never nothing — and that stop is not a
suspension: `standing:reinstate` does not lift it, because lifting it would bring back what a signed
act took away. **Only a new grant takes it out of the way**, one that names the grant
(`supersedes`) and that very stop (`lifts`). The same goes for a `revoked` line nobody signed and
for a grant that names another as replaced without being honoured itself: they do not do what they
ask, and they stop what they name. **The stop that stands is the last one written** — a seat's, the
house's own after an act, a watcher's «fired»: a person lifts it by its name, which is the name of
every line before it, and what is said of the grant says how many stops were written since it was
last in force and the first of them. **And a reinstatement holds only while the recognition of
whoever signed it stands**: its line says which recognition of its signer it was signed over, and a
person who lifts a suspension and then stops being that recognition — by leaving, or by losing in
place the word that makes it a person — does not bring the grant
back with them — the suspension is lifted again, by a person. An ordinary suspension — `standing:suspend`, a falsifier that
fired — is lifted as before, by a person who names it.

| Operation | Who | What it does |
|-----------|-----|--------------|
| `standing:grant --sign` | a person | gives a grant; refused over an operation that itself gives authority, over a verb built in the house, over an operation whose unit cannot be told, above a `compensatable` ceiling, or without a watched falsifier. One that supersedes a **suspended or stopped** grant names the stop it lifts (`lifts`), and its signer answers for the seats of the grant it replaces |
| `standing:suspend` | anyone recognized | stops a grant — no scope, no signature, and never refused for its reason. Every act it covers is the person's again |
| `standing:reinstate --sign` | a person | lifts a suspension, **naming the very suspension it lifts**; an older signature or a line written by hand lifts nothing — and a stop left by a withdrawal or a replacement that no longer holds is not a suspension: it lifts none of those |
| `standing:revoke --sign` | a person | withdraws a grant for good |
| `standing:granted` | the terminal | the grants, where each stands and why — **as the judge honours them**: `not honoured` when nothing a grant covers would run, and which operations are not when only some are — and what happened under it |

Wherever the house says a grant to a person — what `standing:grant` answers to whoever has just
signed, and the listing — each value the grant fixes is printed **as it is spelled, and whole**:
text in quotes, so that the word `true` and the answer true are never the same line, and never
through the shortened line a refusal says back, which stops at 95 bytes. Two values that differ
after that were one line on the screen (the contract's tenth review; greenhouse decisions/0615).
The arguments a measuring or a watching run may carry are named too (`path: any value`): a yes
counts only from the run a condition describes, and what a run may carry is half of that.

The house suspends a grant itself when a watcher reports its falsifier fired — the line that says
so is the suspension — and when what an act touched, or says it consumed, is not what was judged.

A book that does not verify refuses **every enrolled seat**, whatever it calls: the house cannot
tell what any grant in it names, and «nobody granted anything» is the one reading it must not fall
back to. It also takes no line from anyone — not a grant, not a reinstatement, not a withdrawal,
not a suspension — and says so in those words. A person's own signed call and the operator's
terminal run as they do in a house with no book: that is how it gets repaired. «A person» here is
a key that holds `identity:enroll`, read from the ledger of identities, which does not depend on
the book.

**What this does not do — say so before relying on it.**

- **It cannot bound money.** There is no effect axis for it and nothing says an operation spends.
  Do not grant over one that does: that rule is yours to keep, the house cannot.
- **It does not answer a consent question.** At the terminal a seat still signs its own call; in a
  session that asks, the person still answers.
- **It judges a seat, not whoever holds the operator's shell.** A key the house never recognized
  runs at the terminal with every scope, and nothing here reaches it.
- **It detects a swap, it does not prevent one.** The digest is read before the act and again
  after, and the act says what it consumed; a mismatch suspends the grant, and the act has already
  run. An act that streams its input to something else can still be shown other bytes than the ones
  it reports: closing that needs the house to hand the handler a snapshot it owns, which this does
  not do.
- **A handler that reads its caller's authority without declaring the argument is not seen.** The
  floor looks at the handler's declared parameters.
- **A grant is bound to the host, not to the house.** A grant signed for one house verifies in
  another house on the same host where the same keys are recognized.
- **A key that holds `identity:enroll` is never a seat to a broken book.** A grant may name such a
  key as its seat, and while the book verifies it governs that key like any other. Broken, the key
  goes through on what it holds on its own. Whoever recognizes identities can make a seat no grant
  names, so the grant never bound it — but do not name such a key as a seat and count on the grant.
- **The book is not a seal.** Its digests carry no key: whoever can write the file can drop lines,
  change them, add them, and compute every digest again. What such a writer cannot make is a grant,
  a reinstatement or a withdrawal — those carry a person's signature. Everything else in it — what
  was measured, what a watcher saw, what was absorbed or refused, a suspension, and what each
  operation was when a grant was given, which recognition of each key it was given over — is the
  house's own word, unsigned. Beside the book the house keeps its **head** (how many lines, and the
  last digest), read before the book is, so a book that was emptied, truncated, deleted or put back
  from an older copy does not verify instead of reading «nobody granted anything»; a head that is
  not a regular file is a fault too. **The head is not an anchor against whoever writes both
  files**: it is on the same disk and is the same user's, and rewriting the two gets past it. **So
  does deleting it**: a book that holds lines and no head is read as one whose house never kept a
  head, so whoever can write that folder cuts the book back to before a withdrawal and removes the
  head, with no digest to compute — the book verifies and the grant is in force. Only a witness
  outside the machine would stop either, and this has none. Keep the house's files out of
  reach of whoever its seats run as.
  A judgment reads the book with no lock, and a line being written may be there by halves for an
  instant: a reading that does not end in a line break is made again, a bounded number of times, and
  a book that stays without its last line break is a fault.
- **The keyring that judges must hold the public key of whoever granted.** A seat that runs in its
  own keyring needs that public key imported, or the grant is not honoured there.
- **A suspension is cheap, and bounded** (decided by Rod, 2026-10-12: D15). Any recognized principal can
  hand every absorbed act back to the person. Nothing widens. A stop is **never refused for its
  reason**: the book keeps at most 256 characters of a line of plain text, the spelling of anything
  else, and nothing when nothing was said. Characters are the code points of the text, never its
  bytes; and beside a reason it does not keep as it came, the line keeps how many characters it had
  and the SHA-256 of its bytes, so whoever holds that reason can show it is the one. A stop's line
  keeps no signature — stopping asks for none. And a key's second stop of a grant it already stopped is
  answered and **not written** — every call of every seat reads the whole book, and a few hundred
  stops with long reasons made every command of the house die of its size. «Already» is read from
  the book, not from who anybody is today: a lift written after a key's stop means its next stop is
  written, whether or not that lift holds. At the terminal a reason that is not text is spelled
  before the call is signed, so the signature refuses no stop either.
- **What a line keeps of a call is bounded, and nothing else about it is** (a proposal, not
  decided). Every line keeps the arguments of its call as they came when they are at most 256 bytes
  as the book spells them, and otherwise their length and their SHA-256: an act is lent whatever it
  carries, and a no, a «fired» and a refusal are written whatever they carry. A yes and a sign of
  calm are taken only from a run whose arguments a line keeps as they came — a grant describes that
  run argument by argument. A sign of calm of one key is written again once its last one is a
  quarter of the falsifier's window old; a seat's refusals under a grant are kept up to thirty-two
  between two lines that change the grant's standing. A no, a yes and a «fired» are written every
  time they are said.
- **The book that fills** (decided by Rod, 2026-10-13: D18). **A book longer than 8 MiB is a
  fault**, said — no seat acts, nothing is added, no stop is written either, a person is still
  answered. **From 4 MiB the house says so**: `standing:granted` carries it under `book`, and the
  answer of every act a seat is lent carries it under `standing_book`, naming the two files a person
  keeps. **And one seat alone does not fill it with what speaks for it.** What a grant's seats write
  under it has a budget: an act a seat was lent and a refusal it was given name their grant; a yes
  and a sign of calm are written under every grant that operation measures or watches *and that
  names the caller as a seat*. Each grant may have 3,000 lines of its seats written under it
  between two acts of a person: the one that gives it, and each one that lifts it. Past that the
  house writes ONE line, a stop of that grant `by the house`, and nothing more its seats say for
  it, until a person lifts it with `standing:reinstate`, where the count starts again. An honest
  seat spends two lines an act, a receipt and the act: 3,000 lines are 1,500 acts, a day at an act
  a minute, and then a person looks. A seat that holds several grants has a budget under each.
- **A no and a «fired» are not asked the budget** (the seventh review; decided by Rod,
  2026-10-13). They were: said while a grant was stopped for its budget they were not written, a
  person lifted the stop the house named, and the act was lent on a candidate a no had been said
  of. What narrows is written whatever a grant stands as and whatever it spent, from every door,
  whoever says it — a «fired» written over a stop is the stop that stands, and whoever lifts names
  it. **And the budget is the seats':** what a person, another key or the bearer of a token writes
  is not counted under a grant, so whoever cannot stop a grant does not stop it by measuring.
  **What that leaves, said:** nothing but the 8 MiB ceiling bounds a no, a «fired», or anything
  whoever is no seat of a grant writes. One caller that holds the word of an instrument reaches
  the ceiling in about fifteen thousand runs — twenty-six minutes at a terminal — and the house
  then lends nothing until a person keeps the book somewhere else. It says so from half.
- **Keeping the book somewhere else is a person's act, by hand.** No operation does it yet.
  (1) Stop what is running of the house — legs, servers. (2) Move
  `storage/identity/standing.jsonl` AND `storage/identity/standing.jsonl.head`, the two together,
  to where they will be kept; either of the two moved alone is not a book kept somewhere else — the
  house still has one, and nothing is lent under it. (3) The house now keeps no book and judges
  nothing: a person gives again, with a new signature, each grant that should stand. **What is
  left behind, in the book that was kept:** every stop and every withdrawal — a grant that was
  stopped is in force the moment it is given again — and every receipt, the red with the green:
  nothing is lent on a candidate until it is measured again. The kept pair still reads whole when
  it is put, laid out the same, under another folder.
- **The book is read line by line, and a process verifies it once.** What a reading keeps is what
  somebody asks of the book: not the acts a seat was lent, not a sign of calm the same key gave
  again, not a refusal older than the last change of its grant's standing. What a process verified
  it uses again only over the very bytes it verified, read again each time — a file's date and
  size are not asked. A reading still keeps every receipt: a house that measures a new candidate
  before every act keeps about 2 kB of each.
- **A line says whether its caller arrived with the signature of its key** (`arrived`). The
  bearer of a token carries any actor's name; nothing a token's bearer does is a person's act, and
  a line it causes says `unsigned`.
- **An operation is pinned as far as its unit.** Code in ANOTHER unit that its handler reaches — a
  service of another package — can change without the grant noticing. A package edited in place
  under `vendor/`, outside the files of the handler's own class, keeps its reference: the pin says
  what was installed, not what is there, and a package installed as a link to a working copy has a
  reference that does not follow its bytes. An instrument whose own argument weakens it must have
  that argument fixed in the condition's `by`.
- **A broken book is repaired by hand.** There is no operation that repairs it, and a book that
  does not verify takes no line. That includes a book holding a grant today's contract no longer
  reads: a person edits a chained file and its head, or starts the book over and grants again.
- **«The same recognition» is counted, not timed.** The ledger of identities keeps no clock: a
  grant's line records how many times each of its keys had left the house, and a key that left and
  was recognized again is another one. A key whose scopes are typed again while it stays is the
  same; who answers for it is asked on its own, every time.
- **The book grows with what the grant asks for.** Every measurement, every sign of a watcher and
  every act absorbed is a line, and every call of every seat reads all of them. Only the refusals
  and the stops are bounded: whoever holds the word of an instrument or of a watcher writes a line
  with every run of it.
- **On a leg, an act that fails without saying what it consumed suspends the grant.** In the
  process that ran it, a handler that threw and one that answered a refusal look the same from
  outside, so both are read as an act that returned and did not say `acted_on`.
- A grant is bound to the host it was signed on.

## Install

```bash
composer require milpa/app-runtime
```

A host composes it: this package boots nothing on its own and knows nothing about your app. It
receives the session store, the operation catalogue and the model credential from whoever builds it —
which is whoever holds the kernel.

Optional packages widen what it offers, and their absence is handled rather than assumed:
`milpa/auth` for token verification, `milpa/data` for persisting them, `milpa/devtools` for `coa
doctor`, `coa repair` and `coa update`. Without them those surfaces are simply not offered — the app
never promises what it cannot do.

## Asking `coa doctor` from CI

A house can boot and answer 404 on every route, so `coa doctor` answers two questions:

| Call | Ends in 1 when |
|---|---|
| `php bin/coa doctor` | the plugin graph does not close, a plugin cannot be read, or the house does not boot. `coa update` reads this exit |
| `php bin/coa doctor --ci` | any of those, or something leaves the house without service |

What leaves it without service is said with `✗` in both, and there are two causes. `http_entry_mismatch`:
`public/index.php` or `public/worker.php` does not go with the installed `milpa/http` or `milpa/app-runtime`.
`http_middleware_invalid`: `config/http.php` cannot be read, or its `middleware` is not a list of PSR-15 middleware or of
the names of their classes. Only what is certain is said, so an entry the house adapted is never one of them. A request to
the real entry is still the proof that a house serves.

Advice never ends in 1: capabilities installed and unwired, open proposals, what the house has and does not use, or a
command that [cannot work here yet](#what-cannot-work-here-yet).

`--json`, with or without `--ci`, prints one document on one line, and the exit is still the one asked for:

| Key | What it is |
|---|---|
| `ok`, `ci_ok` | the two answers above, both always there |
| `boots`, `boot_error` | whether a fresh process boots the house, and why not. `null` when the graph already said no and nobody was asked |
| `plugins`, `unreadable`, `missing`, `errors` | the graph, and what the resolver teaches of it |
| `service_issues` | rows of `code`, `severity`, `file`, `message` and `action` |
| `warnings`, `notes` | the lines a terminal marks with `!` and with `·` |
| `adoption` | what the house has, and whether it uses it |
| `rollback_debt` | the promised rollbacks nobody here offers. `null` when they could not be read, which is not «none» |
| `readiness` | the commands of the house by state, `operativa`, `inoperante` and `desconocida`, with what each one lacks. `null` when they could not be read |

`adoption` has one row, `selective_http_operations`: whether the plugin that serves the operations builds only the ones
`config/http.php` exposes. Its `status` is `adopted`, `available_not_adopted`, `forced_wildcard` (the house exposes `*`,
which builds the whole catalogue), `custom` or `unavailable`.

A call that was refused (an unknown flag, a word, an app with no `config/plugins.php`) prints `ok`, `ci_ok` and `error`.

## What cannot work here yet

An operation can be installed, declared and listed, and still have no way to work in this house: `screen:declare` needs
the live wire, and the wire needs `live.secret`. An operation says what it needs by name, in its `preconditions`. The
capability that knows registers how to tell, in its `boot()` and before any early return:

```php
ReadinessChecks::in($container)->register('mail.queue_open', static fn (): ?array => $queue->open()
    ? null
    : ['reason' => 'the queue is paused', 'remedy' => 'run `queue:resume`']);
```

| State | When |
|---|---|
| `operativa` | every condition that has a check holds. A condition with no check is one the operation judges on each call, such as an argument or a grant, and does not count here |
| `inoperante` | at least one is known to be missing |
| `desconocida` | none is known to be missing, and a check broke: it threw, or answered something that is no answer |

A check looks at this process and this disk, never at a network. It runs each time a catalogue is shown and each time a
leg of the agent starts. Its reason and its remedy leave on one line, with the secrets of the house redacted and its path
as `.`; what a broken check threw is not repeated, only its class. A remedy names a key or a step, never a value.

**A list shows everything, and a turn offers what can work.**

| Where | What it says |
|---|---|
| `coa list` | marks the command and says once, at the end, what is missing and the remedy. `--json` has `availability` and, when something is missing, `missing` in each row |
| `tools/list` of `coa mcp` | `_meta["milpa/availability"]` and `_meta["milpa/missing"]`. An inoperative tool also says why at the end of its `description` |
| `agent:catalogue` | `availability` and `missing` in each tool. A tool nobody declared as an operation has `availability` in its `cannotSay` |
| `coa doctor` | how many are in each state, and each cause with its commands and its remedy. It never changes the exit |
| a turn of the agent | an inoperative operation is not among the tools, and one line of the prompt names it with its remedy. One whose state is `desconocida` is offered, and its own door decides |

The state is read once, when the leg starts, and does not move while it runs. A call to an operation that was left out
runs nothing and is kept in `session.tool_called`, turned away for `precondition`.

The log of a session tells the steps of a capability apart, so that a failure of the house is not read as one of whoever
worked in it:

| Step | Where it is kept |
|---|---|
| installed | `composer.lock` and `config/plugins.php` |
| operative | `session.readiness_fixed`: the tools by state, what each one lacks, and a digest of the three lists |
| offered | the `tools` of `session.model_called` |
| attempted, delivered | `session.tool_called` |
| seen | nobody records it: without a browser it is not known |
| achieved | `session.closure_derived` |

## Optional application services

After plugins boot, `AppKernel` fills missing bindings for installed packages.
A service registered by `config/boot.php` or a plugin wins for its own contract.
The PSR-17 factories come earlier, before any plugin boots, so `boot()`, controllers and middleware can ask for
`ResponseFactoryInterface`, `StreamFactoryInterface`, `ServerRequestFactoryInterface`, `UriFactoryInterface` and
`UploadedFileFactoryInterface`. All five share one `Nyholm\Psr7\Factory\Psr17Factory`. Bind another implementation in
`config/boot.php`: by the time a plugin boots they are taken, and binding a different one there stops the boot.

* `milpa/sql` (0.2.2 or newer) uses `config/app.php`'s `sql` configuration
  or a lazy SQLite connection to `var/app.sqlite`. A missing database stays
  absent on `db:status`. Booted migration providers contribute first. An
  optional `config/migrations.php` can return a list of `MigrationInterface`
  instances or class names constructible without arguments. Duplicate versions
  and invalid entries fail before a migration runs.
* `milpa/jobs` uses `var/jobs/queue.json` and `var/jobs/idempotency.json`.
  Set `jobs.queue` and `jobs.idempotency` to choose other paths.
* `milpa/openapi` uses `app.name` and `app.version`. Only HTTP-capable operations
  selected in `config/http.php` under `expose` enter the document. An empty list
  yields no paths. An explicit `'*'` selects all HTTP-capable operations in
  the live catalogue. Register your own `OpenApiSourceInterface` for manual routes.
  When `config/http.php` mounts the document with `openapi`, its route needs the
  source during boot, so the default is filled right after `OperationsHttpPlugin`
  boots. Then register your own in `config/boot.php` or in a plugin that boots
  before it. A plugin that boots later and binds another source stops the boot,
  so `http:openapi` refuses to mount the document in that house and writes nothing.

A rejected signed call leaves standing session authority unchanged. With a
sequential store and a matching agent, live session writes use the sequence
returned by the store and publish only after persistence succeeds.

## Passkey gate

**One session, one scope, one middleware the panel names.** `PasskeyPlugin` owns the whole passkey
ceremony — registration, sign-in, the session it mints — and registers `PasskeyGateMiddleware` in the
container under its own class name. A panel (`milpa/admin`, or any route of yours) puts identity in
front of itself by *naming* that class in its middleware list; it learns nothing about `milpa/auth`.
Identity lives where the ceremony lives (greenhouse decisions/0206).

The gate reads the session cookie the sign-in ceremony set and looks it up in the session store — the
cookie value is never trusted on its own. Then:

| the request carries | a browser (`GET` accepting `text/html`) gets | anything else gets |
|---|---|---|
| no live session (no cookie, unknown, expired, revoked) | `302` to `/webauthn/signin?next=<where it was going>` | `401 {ok:false, error:"unauthenticated", signin:"/webauthn/signin"}` |
| a session **without** the scope | `403`, a page: *Authenticated, but the scope `milpa.admin` is not granted*, naming the principal, with a *Use another passkey* link | `403 {ok:false, error:"scope_denied", scope}` |
| a session **with** the scope | the route, with the `AuthContext` attached under `milpa.auth` (`AuthenticateMiddleware::ATTRIBUTE`) — `signed in as passkey:<credential id>` | the same |

`next` is validated server side as a **local absolute path**: `//evil`, `https://x` and `\x` all fall
back to `/`. The sign-in page never redirects to a URL somebody else chose.

**The operator sequence** — from a fresh app to a panel that opens only for your key (run once with a
physical YubiKey, greenhouse evidence/0519):

0. **Install what the door is made of.** A fresh `composer create-project milpa/framework` app does
   **not** ship `milpa/auth` — the ceremony, the session store and the gate middleware live there:
   ```bash
   composer require milpa/auth
   ```
   Since 0.118 a `PasskeyPlugin` declared without it refuses to boot and names this command; before, it
   mounted nothing and a panel naming the gate answered a mute `500`. The `identity:*` operations you
   need below are offered by the runtime on their own; `milpa/agent` + `milpa/ai-gateway` are only for
   the agent operations.
1. **Declare the plugin and the relying party.** In `config/plugins.php` list
   `Milpa\AppRuntime\Web\PasskeyPlugin::class`; in `config/app.php` declare
   `'passkey' => ['rpId' => 'localhost', 'origins' => ['http://localhost:8000']]`. The `rpId` must be the
   host the browser is on, and WebAuthn needs a secure context (`https://`, or `localhost`). `origins`
   lists **exactly** what the address bar shows — scheme, host and port — for every place the house is
   served from; a ceremony from any other origin is refused, and the list is never guessed from the
   request. Without `rpId` the plugin mounts nothing — a relying party nobody chose is one nobody can
   trust; with `rpId` and malformed `origins` it refuses to boot, naming the key; with `rpId` and no
   `origins` at all (a house made before 0.201) it holds every ceremony to the origins a new house gets
   written — see *Upgrading*. With both, and no session store registered by the host, the plugin
   provides one (`var/passkey/sessions.json`).
2. **Register the key.** Open `GET /webauthn/enroll`, press *Register with passkey*, touch the key. The
   page prints the **credential id** (base64url). The credential is now *registered* — the house holds
   its public key — but *recognized* by nobody: registering grants nothing.
3. **Root the credential id out of band.** `config/identity.php`:
   ```php
   <?php return ['rooted' => ['<credential id>']];
   ```
   The root is read, never written, by the running app: the only way in is this file.
4. **Enroll it with the panel's scope** — a governed, signed operation:
   ```bash
   php coa identity:enroll --fingerprint=<credential id> --scopes=milpa.admin --sign
   ```
   How this is authorised today: `identity:enroll` is declared `requiresConfirmation: true`, so the CLI
   refuses it without `--sign`. `--sign` signs *this exact call* — operation, arguments, host — with your
   gpg key (the YubiKey through gpg-agent); the runner verifies the signature and hands the handler a
   `GrantedAuthorization`. The handler then checks that the grant covers `identity:enroll` for **this**
   fingerprint, that the id is in `config/identity.php`'s `rooted`, and only then writes the recognition
   to `storage/identity/enrollments.json` with `authorized_by: key:<your fingerprint>`. `--scopes` is an
   array argument — repeat the flag for more than one (`--scopes=milpa.admin --scopes=agent:read`).
   Over `http`/`mcp` the operation additionally requires a caller holding the `identity:enroll` scope.
   On the CLI a currently recognized signer's scopes are checked after signature verification;
   `identity:enroll` requires that scope. A key never recognized retains the local bootstrap behavior.
   To make your gpg key the house's *recognized* root
   as well — so the ledger names it (`authorized_by: bootstrap`) and the same enrollment can run over
   `http`/`mcp` — bootstrap once, on an empty house, before rooting the credential:
   ```php
   <?php return ['bootstrap' => true, 'rooted' => []];   // config/identity.php, first run only
   ```
   ```bash
   php coa identity:bootstrap --scopes=identity:enroll --sign   # one touch: your key becomes the root
   ```
   `identity:bootstrap` refuses once `rooted` is non-empty or anything was ever recognized — it is a
   one-time act. Then write the credential id into `rooted` and enroll as above. Revoking
   (`php coa identity:revoke --fingerprint=<credential id> --sign`) lays `revoked_by` over the entry
   and the sign-in list stops offering the key; enrolling the same id again re-admits it and keeps the
   revocation in the entry's `history` — the ledger records facts, it erases none (greenhouse
   decisions/0207). Active passkey sessions use the enrollment's current scopes on every request:
   reducing permissions takes effect immediately without requiring a new sign-in. An empty scope
   list preserves authentication and grants no scoped access (a minted token's too, since the release after
   0.220.2 — see *Upgrading*); revocation ends the session.
5. **Name the gate.** Where the panel's middleware is declared (`admin.middleware` for `milpa/admin`,
   the `middleware` of any `Route` of yours):
   ```php
   'admin' => ['middleware' => [Milpa\AppRuntime\Web\PasskeyGateMiddleware::class]],
   ```
6. **Sign in.** `GET /milpa/admin` → `302` to `/webauthn/signin?next=/milpa/admin` → *Continue with a
   passkey* → touch → the cookie is set and the browser returns to the panel, `200`.

If *Continue with a passkey* does nothing — no dialog, no error, the button stays disabled — a browser
extension has most likely replaced `navigator.credentials.get` (password managers that offer their own
passkeys do; the console shows the extension's content script). The pages now say so before waiting on
the call; retry in a browser profile without that extension (greenhouse evidence/0519).

Why the sign-in page works with a hardware key: enrollment registers a **non-discoverable** credential
(`residentKey: discouraged`, so a key with scarce slots is not consumed), and a browser only finds one of
those when the request names it. The authentication and intent options therefore return
`allowCredentials` with **every credential id that is registered AND enrolled** — `POST /webauthn/register`
stays open and registering grants nothing, so a key nobody enrolled is never offered; an id is not a
secret, the private key is. The intent page (the D-01 approve ceremony) now requests
`userVerification: 'required'`, the same bar the enrollment ceremony sets (greenhouse evidence/0486).

**Config keys** (`config/app.php`, under `passkey`):

| key | default | what it decides |
|---|---|---|
| `passkey.rpId` | *none — required* | the relying-party id every assertion binds to; without it, no routes |
| `passkey.origins` | *derived from `rpId` when absent:* `http://localhost:8000` for `localhost`, `https://<rpId>` otherwise | the exact origins (`https://host[:port]`; plain `http` only on `localhost`/`127.0.0.1`/`[::1]`) a registration, sign-in or intent may come from; malformed, the plugin refuses to boot; absent, `coa doctor` says so and `capabilities:enable identity` writes them |
| `passkey.cookie` | `milpa_session` | the cookie the session id travels in (HttpOnly, SameSite=Strict) |
| `passkey.ttl` | `3600` | session lifetime in seconds, from the moment the ceremony mints it |
| `passkey.sessions` | `<root>/var/passkey/sessions.json` | where the provided `FileSessionStore` writes — ignored when the host registered its own `SessionStore` |
| `passkey.gate.scope` | `milpa.admin` | the **one** scope `PasskeyGateMiddleware` requires (the `*` wildcard an `identity:bootstrap` root holds also opens it) |

`POST /webauthn/register` stays open: registering grants nothing, enrolling is the act, and the root gate
is the file only you write.

Every ceremony — registration, sign-in and intent — also demands **user verification** (the PIN or the
biometric, not just a touch), and each options response says so (`userVerification: 'required'`).

**What the container hands out** once the door is booted, so a host that runs a passkey ceremony of its
own (a signature, an approval) never repeats a path:

| service id | instance | backed by |
|---|---|---|
| `Milpa\Auth\WebAuthn\RelyingParty` | the one relying party every ceremony is verified against | `passkey.rpId` + `passkey.origins` |
| `Milpa\Auth\WebAuthn\PasskeyCredentialStore` | `FilePasskeyCredentialStore` | `<root>/var/passkey/credentials.json` (`PasskeyPlugin::CREDENTIALS_PATH`) |
| `Milpa\AppRuntime\Web\RegisteredCredentialIds` | the ids in that ledger, for `allowCredentials` | the same file |
| `Milpa\AppRuntime\Identity\EnrollmentStore` | `FileEnrollmentStore` | `<root>/storage/identity/enrollments.json` (`PasskeyPlugin::ENROLLMENTS_PATH`) |

The plugin owns these: a host that registered a different class under one of those ids first makes the
boot fail loudly rather than run two ledgers.

### The session on the operations surface

The same session is a **principal of the operations surface** (greenhouse decisions/0208). Once the door
is wired, `PasskeyPlugin` also registers `Milpa\AppRuntime\Web\PasskeySessionMiddleware` — under its own
class name, and as the container's `Milpa\Auth\Contracts\AuthContextFactory` (the same instance; a host
that registered its own factory keeps it). It reads the cookie and puts the resulting `AuthContext` under
`milpa.auth`, exactly where `AuthOperationHttpPolicy` judges every operation that declares `scopes` — so
a browser signed in with a key holding `agent:run` can `POST /agent`, and one without it gets `403`.

- **Precedence — the Bearer decides.** If `AuthenticateMiddleware` already left a context that is
  *authenticated* or *invalid*, the request passes through untouched: a rejected Bearer is never
  laundered by a cookie. Only an absent or anonymous context lets the cookie speak.
- **Revocation parity.** The cookie is worth what it is worth at the panel's door: resolved through
  `milpa/auth`'s `StartSession` and re-checked against the enrollment ledger on **every** request. A
  revoked passkey's session is destroyed, the response carries an expiring `Set-Cookie`, and the request
  goes on **anonymous** — no error from the middleware; the operation's policy answers `401` if it needed
  an actor. The ledger judges only `passkey:*` principals: a session the host minted itself through
  `milpa/auth` under the same cookie (`token:…`, `user:…`) is attached as it is and never destroyed here.
- **CSRF posture.** A mutating request (`POST`, `PUT`, `PATCH`, `DELETE`) authenticates from the cookie
  **only** when its `Content-Type` is `application/json` (parameters allowed) **and**, if `Sec-Fetch-Site`
  is present, it says `same-origin` or `none`. Otherwise the cookie is ignored — not even read — and the
  request continues anonymous. `GET`/`HEAD`/`OPTIONS` authenticate from the cookie unconditionally.

Compose it in `public/index.php` after the Bearer middleware and before the handler (`milpa/framework`
ships this composition as `App\Http\IdentityChain`, executed by its own test):

```php
use Milpa\AppRuntime\Web\PasskeySessionMiddleware;
use Milpa\Auth\Contracts\CredentialVerifier;
use Milpa\Auth\Http\AuthenticateMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

$container = $kernel->container();
$chain = [];
if ($container->has(CredentialVerifier::class)) {
    $chain[] = new AuthenticateMiddleware($container->get(CredentialVerifier::class));   // the Bearer decides first
}
if ($container->has(PasskeySessionMiddleware::class)) {
    $chain[] = $container->get(PasskeySessionMiddleware::class);                       // the cookie speaks when it said nothing
}
foreach (array_reverse($chain) as $middleware) {                                       // nest: first declared runs first
    $handler = new class ($middleware, $handler) implements RequestHandlerInterface {
        public function __construct(private readonly MiddlewareInterface $m, private readonly RequestHandlerInterface $next) {}
        public function handle(ServerRequestInterface $r): ResponseInterface { return $this->m->process($r, $this->next); }
    };
}
$response = $handler->handle($request);
```

## Telegram: told there, decided here

**A new surface, the same operations** (greenhouse `decisions/0572`). `Milpa\AppRuntime\Telegram\TelegramPlugin`
sends a card to one Telegram chat when something waits for a person — a seat's refused call (`identity:grant`) or a
session's open question (`agent:answer`) — and rewrites the card when it is settled. It adds **no way to decide**: a
card's button is a link to the house, where the passkey sign-in and the panel's own ceremony do what they do without
Telegram. Nothing comes *in* from Telegram: no webhook, no polling, no callback. A chat is a place to be told, never a
principal.

List the plugin **after** `PasskeyPlugin` in `config/plugins.php`. It sends nothing and mounts no route until the house
declares all of:

| Key | What it is | Where it is written |
|---|---|---|
| `telegram.token` | the bot's token | the secrets overlay: `provider:declare --key=telegram.token --value=… --sign` |
| `telegram.chat` | the chat cards go to | the secrets overlay: `provider:declare --key=telegram.chat --value=… --sign` |
| `telegram.for` | the principal that chat *is* — `passkey:<id>` or `key:<fingerprint>`. Cards are derived for that one principal, under the same rule the panel's frontier follows | config |
| `telegram.link` | the origin a phone reaches the house at. It must be one of the passkey door's own origins (`passkey.origins`, `MILPA_PASSKEY_ORIGINS`) | config |

Optional: `telegram.landing` (the panel's local path, `/milpa/admin/s/agent`), `telegram.ttl` (seconds a link lives, `900`),
`telegram.detail` (`names`, or `none` for cards that name nothing), `telegram.locale` (`en`, `es`) and `telegram.api`
(the Bot API's base URL). `telegram:status` says which key is missing and how many cards were sent — never what a key
holds; `telegram:notify` runs one pass by hand.

**What a card carries.** That something waits, and — unless `detail` is `none` — the names the house itself coined for
it: the scope and tool of a refusal, or the operation of a question. Never a session's goal or id, a question's text, a
call's arguments, a path, a diff or an invitation. Plain text, no parse mode.

**What the link is.** `<telegram.link>/telegram/open/<token>`: 32 random bytes whose sha256 is what
`var/telegram/cards.json` keeps. Without a passkey session every token — minted or not — goes to the sign-in. With one,
the door asks the house again whether that card still waits for that principal; a yes spends the link and redirects to
the panel, anything else answers one `410`. It is continuity, never authority.

## Upgrading

### After 0.255.0 — every page runs under a strict Content-Security-Policy

No page of this package carries a `<style>`, a `style=`, an executable inline `<script>` or an Alpine expression, so
`default-src 'self'; script-src 'self'; style-src 'self'; object-src 'none'; base-uri 'self'` blocks nothing in it. It
needs `milpa/live-web` 0.37. The policy lets Alpine run once the house serves its CSP build; see the migration guide of
`milpa/live-web` for the renderers you wrote.

- **`LivePlugin` answers three more routes under its own**: `/live/assets/live-page.css`, `/live/assets/theme.css` and
  `/live/components/{file}`. A host that builds `LiveComponentPageController` by hand answers them with
  `LiveAssetsController`, which takes the theme store and the `ComponentFiles` it serves from.
- **The theme is a file**, `theme.css?v=<its content>`, and no longer a `<style id="milpa-theme-morph">`.
- **The three runtime files are linked with `?v=<their content>`**, so an updated house never hands new markup to the
  runtime a browser kept.
- **`BoardPlugin` serves the board's look** from `/board/assets` and no longer from the public CDN. A house that wants
  the CDN sets `board.assetBase` to `BoardPage::DESIGN_BASE` and allows that origin in `style-src`.
- **A renderer you copied from the composition skill** still works with the standard build of Alpine and does nothing
  with the CSP one: replace its `@click="act(...)"` with `AlpineBinding::action(...)`.
- **A part of a tree takes `type`, `props` and `visibleWhen`, and any other key is refused** by `screen:declare`,
  `screen:draft` and `component:define`. A `visiblewhen`, or a `visibleWhen` among the props or beside a whole screen, was
  read by nothing and the part was shown to everybody. The refusal names the key and its `path`. A screen that is already
  declared goes on being shown as it was: look in `config/screens.json` and `config/components.json` for one of these, and
  declare it again.

### After 0.254.2 — one compiler for every door of a screen, and what cannot work is said

- **A word of the house can be a child of a literal tree.** It was refused by `screen:declare`; now it is compiled where
  it is, with its own `columns`, `rows` or `source` in its `props`. `component:define` names in `usedBy` the screens that
  have the word at any depth.
- **`screen:draft` and `screen:declare` accept and refuse the same.** A draft used to take a tree without a prop its
  component needs, a binding of something nobody has, or a binding and the rows it reads. It is refused with the `path`
  and the reason a declaration gives, and so is a draft that was saved like that when it is previewed or promoted. A
  screen that is already active goes on being shown.
- **A part that some reader could see needs a preview**, also when it asks for one scope and not another. Such a part was
  never asked for one.
- **A part cannot say by hand which word it was compiled from**, and a `visibleWhen` that is not a predicate is refused
  instead of showing the part to everybody.
- **`Milpa\AppRuntime\Web\ScreenDrafts` takes a `ScreenCompiler`** where it took `$validate` and `$compile`, and
  `DeclaredScreensPageProvider` takes one where it took `ComponentWords`. A house gets both from its container; only code
  that builds them by hand changes: `new ScreenDrafts($store, $directory, new ScreenCompiler(), $build)`.
- **What cannot work in this house is said, and is not offered in a turn.** With no `live.secret`, `screen:declare`,
  `screen:observe` and `component:define` are `inoperante`: the agent no longer gets their contracts, and one line of its
  prompt says what is missing and how to mend it. `coa list`, `coa mcp`, `agent:catalogue` and `coa doctor` go on listing
  them, with that state. See [What cannot work here yet](#what-cannot-work-here-yet).

### After 0.254.1 — an answer says what it could not do

- **`screen:types` says whether the live wire is mounted**, in `operational`. With no `live.secret` it answered
  `{"types":[],"unavailable":[]}`, the same as a house with no components. Now `operational` is `false`, `reason` says
  why and `remedy` names the key to declare. It never carries a value of the configuration.
- **`screen:declare` refuses a word of the house as a child of a literal tree**, with the `path` of that child, and
  stores nothing. It used to answer `ok: true` for a screen whose page was a 422. Declare the screen with the word as
  its `type`, or compose it inside another word with `component:define`.
- **A change of theme can be taken back.** `ui:theme:set` and `ui:theme:reset` keep one copy of the theme that was there,
  in `config/theme.previous.json`, and `coa ui:theme:reset --previous --sign` puts it back. Run twice, it alternates.
  With no copy it is refused and the theme stays. Both answers carry the call that undoes them, in `undo`. A theme set
  several times in one trial leaves the copy of the theme the trial started from.
- **A `config/theme.json` that cannot be read is said and not written over.** `ui:theme:get` and `ui:theme:set` answer
  `stored_theme_unreadable`. `ui:theme:set` used to start from Milpa's defaults and lose what the file held. Mend it, or
  run `ui:theme:reset`, which keeps its bytes in the copy.
- **A stale worker also asks whether the next one would serve.** A middleware of `config/http.php` that is not there
  stops `public/worker.php` as it starts, and the kernel boots without reading that list: the worker left and each
  replacement died. Now it stays and answers 503 with the reason until the file is mended. It asks in the same new
  process that boots the house, because its own still finds a class whose file is gone.

### After 0.252.0 — `coa update` does not take down an entry that answers

A house born before `milpa/framework` 0.60 builds its request in `public/index.php` with Nyholm's creator alone. That
leaves two `Host` values on it, and `milpa/http` answers 404 to those from 0.7 on: after `coa update` every route was a
404, in a house that boots.

- **`coa update` refuses that change and writes nothing.** It boots a copy of the house as Composer would leave it, and
  the runtime inside that copy says no. So it also reaches a house whose own runtime is older, from 0.202 on. A plain
  `composer update` asks nobody.
- **The way forward, in this order**, and `GET /` answers 200 after each step:

  ```bash
  php bin/coa update 'milpa/*' 'milpa/http:<0.7'
  php bin/coa framework:apply --version=0.60.0 --sign
  php bin/coa update
  php bin/coa framework:apply --sign
  ```

  The first step moves the whole family and holds `milpa/http` below 0.7, where the old entry still answers. Naming
  packages one by one leaves the runtime behind when another one of the house holds it. Without `--version`, the second
  step is refused while `milpa/http` is older than 0.8, which the newest entry needs.
- **Take the second step only after the first one ended in 0 and `composer show milpa/app-runtime` says 0.248 or later.**
  The entry of 0.60.0 calls `AppKernel::config()`, which came in 0.248. The runtime that judges that step is the one the
  house already has: an older one says `house_boots: yes`, and the next process answers 503. From 0.253.1 on, an entry
  that calls a method of `AppKernel` the installed runtime does not have is refused, and nothing is written.
- **A house that requires `milpa/devtools` below 0.44.1 widens that first**, or Composer moves nothing:
  `composer require --dev --no-update 'milpa/devtools:>=0.44.1 <1.0'`.
- **`framework:apply` ends in 1 when it is refused**, from 0.253.1 on: no git to come back with, no birth record, a release
  that could not be fetched, or one the house does not boot with. It used to end in 0. With nothing left to take it still
  ends in 0, so these steps can be run again.
- **`framework:apply` leaves a file the house changed as it is.** `coa doctor` and `coa update` say so before the update
  and give the line to write there. An entry with an adaptation of its own is never refused, only asked about.
- **They also name `src/Plugins/OperationsHttpPlugin/OperationsHttpPlugin.php` when it is older than 0.64.0**: it builds
  every operation of the house on each request, where the newer one builds what the app declares.

A request that writes nothing no longer prepares the boot check of a write, nor a listener for an OpenAPI document that
nobody installed. The first write prepares it, and one that failed to prepare is prepared again by the next.

`work:snapshot` answers `closure`: whether the session would close now, and `objectives`, one row for each task, class
and verb it recorded, with its last change, where that change is, what verified it and every reason still missing.

In that `closure`, a class verified in a trial counts as verified once the trial is promoted. Before, no call could give
one written in a trial its verification. It counts while the house holds the same bytes the check read, by SHA-256: a
later change to the file, an undo, or a trial left open with a change to it takes it back until it is verified again. A
trial that nobody promoted verifies nothing.

`capabilities:enable` answers `catalogue`: the source, date and signature of the index it was resolved with. Those facts
stood at the root of the answer (`verified`, `derived_at`, `age_seconds`, `index_source`, `registry`, `signature`,
`key_id`, `fallback_reason`), where `verified: no` read as an install that failed its check. A script that read them
there reads them under `catalogue` now. `capabilities` and `capabilities:refresh` answer as before.

Its `hint` names the command a package opens (`php bin/coa mcp`) when that is all it brings, and `coa list` otherwise.

### After 0.251.2 — the terminal runs only what it heard

`coa` used to read a flag with no `=` as «yes», drop the word after it, and leave out in silence a flag or a word it
did not know: `coa serve --port 8770` listened on port 1, and `coa routes:list --dry-run` ran.

- **A value may follow its flag**: `--port 8770` and `--port=8770` say the same. A value that begins with a dash goes
  after the `=`, except a negative number where a number is expected. `--` ends the flags.
- **A flag that is not a switch needs its value.** `coa serve --port` is refused, exit 1, and nothing runs.
- **A flag the operation does not declare, and a word with no place, are refused** the same way, for every operation
  that declares its input. A word never replaces a field that a flag already names.
- **`--sign` and `--json` take no value.** `--sign=false` used to sign. A value there is refused, after an `=` or as a
  loose `true` or `false`, and nothing is signed.
- **`coa update` and `coa repair` refuse a flag they do not have, and a word that names no package.** `coa update
  --dryrun` used to update. Their flags are the ones `--help` lists; `--sign` and `--json` are not among them.
- **`ui:theme:get`, `ui:theme:reset`, `screen:types`, `screen:readings` and `screen:list` take nothing, and say so.**
  `coa ui:theme:reset --dry-run --sign` used to delete the theme. After 0.254.1 the reset
  takes `--previous`, and only that.
- **`coa sandbox:undo` and `coa plugins:disable-unsafe` on a house that does not boot** follow the same rule.
- **`coa standing:suspend` does not**: a stop is never sent back for how it was worded. Whatever is not its grant is
  its reason.

A script that relied on a word or a flag being ignored now stops, and the message names it.

`coa <command> --help` (and `-h`, and `coa help <command>`) now answers about that command: what it does, its flags
with their types and defaults, and whether it asks for a signature. It used to print the whole catalogue, which `coa`,
`coa help`, `coa --help` and `coa list` still do. `coa list --json` gives that catalogue as one line of JSON:
`{"ok": true, "read": […], "change": […], "also": […]}`. `--help --json` does the same for one command.

`http:expose`, `http:unexpose` and `http:openapi` take `--dry-run`. It passes the same guards, asks the same boot
witness about the file as it would be, and answers the exact lines of `config/http.php` it would change. It writes
nothing and asks for no signature.

`coa house:start` prints the founding and the recipe steps as they run: with `--sign`, and with the two fields founding
requires for you to fill in.

`coa mcp` in a house without `milpa/mcp-server` now leaves with 1 instead of 0, and names the line that switches it on.

### After 0.220.2 — a token minted with no scopes holds none (breaking)

**This one breaks on purpose.** Up to 0.220.2 a token minted with no scopes — `token:new --actor=ci` with
`--scopes` omitted, empty, or mistyped (`--scope=…` is dropped in silence) — was read by the terminal, by
`coa mcp` and on the agent's leg as «nobody identified» and handed the surface's default, `*`: with it in
`MILPA_TOKEN` an unsigned call ran whatever a scope guards, lasting changes included, and minted itself a
token with every scope (greenhouse decisions/0616). Over HTTP the same token always held nothing, and a
call that demands consent always asked for a signature.

- **A token holds what it declares, none included**, at the terminal, over `coa mcp`, in `coa shell`, in
  `coa chat` and on the agent's leg. The default stays where greenhouse decisions/0311 put it: with a
  caller that presents no token, or one that does not verify.
- **A token you minted without scopes stops opening anything a scope guards.** `php bin/coa token:list`
  shows it as `— none: it holds nothing`; the refusal says `This token declares no scopes, so it holds
  none` and prints the line that mints one that does. Revoke it and mint another:
  `php bin/coa token:new --actor='ci' --scopes='["<scope>"]' --sign` (`*` in place of a scope grants every one,
  asked for by name).
- **`token:new` no longer mints without a scope.** Omitted, empty, blank or not text: it refuses before a
  secret exists and says what to type.
- **`coa shell` and `coa chat` ask what a presented token holds.** They asked only whether one was
  presented, so a token holding one unrelated scope made there any lasting change that demands no
  consent. They now ask the admission the terminal asks first: the scopes the operation declares, the
  host's call policy and its permission judge. A token that drives the chat needs `agent:run`, and
  `agent:answer` to answer what a turn stops to ask.
- **A flag that was not heard is refused where it delegated in silence.** `identity:invite` takes its
  scopes as an option whose default is the widest invitation the house mints; the terminal dropped a
  mistyped `--scope=agent:read`, and a bare `agent:read`, and minted that default. `identity:invite`,
  `token:new`, `token:list` and `token:revoke` now refuse a flag they do not declare (`unknown field
  'scope'`) and a word given with no flag — so `token:new --expires=…` is an error too: tokens have no
  expiry. Asking for an invitation with no scopes still mints the default.

### 0.201.x — a house from 0.200.x keeps booting without `passkey.origins`

0.201.0 refused to boot any house that declared `passkey.rpId` without `passkey.origins` — and that is every
house whose `capabilities:enable identity` ran on 0.200.x, which wrote the id alone (greenhouse
evidence/1067). From this release such a house boots, and its door is held to exactly the origins a new
house gets written: `http://localhost:8000` for `localhost`, `https://<rpId>` for any other id — derived from
the declared id, never from the request. `passkey.origins` declared but malformed still refuses to boot.

- **Write them down.** `php bin/coa doctor` names the house and the origins it runs on; `php bin/coa
  capabilities:enable identity --sign` writes them into `config/app.php` right beside the `rpId`, and
  touches nothing else there. If the house is served from anywhere else (another port, a domain), list
  that origin instead.
- **`coa doctor` asks whether the house boots**, in a fresh process, after the plugin graph closes: a
  house whose graph closes but whose boot dies says `✗ this house does not boot: <reason>` and exits 1 —
  so `coa update`, which reads that exit, no longer reports `boots: 1` over a house that does not.

### 0.201.0 — passkey ceremonies are held to `passkey.origins` (milpa/auth 0.11)

`milpa/auth` 0.11.0 checks what its WebAuthn verifiers used to skip: the clientDataJSON **origin** must be
one the relying party lists (exact string), and the authenticator must report **user verification**. Its
verifiers, `PasskeyAuthenticator::authenticate` and `PasskeyLogin::login` take a `RelyingParty` instead of
a `string $rpId`. This release adopts it and **conflicts with `milpa/auth < 0.11`**, so Composer will not
pair it with an older one; the reverse pairing — 0.11 under an older app-runtime — fails closed, answering
every sign-in and registration with a `500`. Update both together.

- **Declare the origins.** In `config/app.php`, next to `rpId`:
  ```php
  'passkey' => ['rpId' => 'example.com', 'origins' => ['https://example.com']],
  ```
  List every origin the pages are served from — `https://admin.example.com` is not implied by
  `example.com`, and `https://example.com:8443` is not `https://example.com`. On a laptop,
  `'rpId' => 'localhost', 'origins' => ['http://localhost:8000']` (the port `php bin/coa serve` uses).
  A house that declares `rpId` with malformed `origins` **refuses to boot**, naming the key; one that
  declares neither keeps mounting nothing, as before. `capabilities:enable identity` writes both. (0.201.0
  also refused `rpId` with no `origins` at all; the next release boots it — see above.)
- **Keys without user verification stop signing in.** The pages already asked for
  `userVerification: 'required'`; a key that nevertheless answered without the PIN or biometric was
  accepted and is now refused. Registered credentials keep working — nothing stored changes.
- **The ledgers are services.** `RelyingParty`, `PasskeyCredentialStore`, `RegisteredCredentialIds` and
  `EnrollmentStore` are registered in the container (see *Passkey gate*); a host that built them from
  `var/passkey/credentials.json` or `storage/identity/enrollments.json` can ask for them instead.
- **Code that constructed the door by hand** passes the `RelyingParty` where it passed the rpId:
  `PasskeyController` (8th argument), `PasskeyIntentController` (3rd), `PasskeyIntentProof` (2nd) and
  `PasskeyIntentAdmission::admit()` (1st).

### `events:catalogue` answers for the APP, not for the process

An emitter declares its events to the dispatcher **when it is constructed**, so a CLI process that builds
almost none of them heard about almost none of them: measured on fresh cattle, the catalogue listed **7 of
the family's 24** framework events (greenhouse decisions/0228, second slice). The package now speaks for the
emitter nobody built — it names a `Milpa\Interfaces\Event\DeclaresEvents` holder in its own manifest, and
this fold reads those manifests and declares on the emitter's behalf, so `events:catalogue` and
`house:context`'s `events` section both answer for what the app HAS installed.

```json
{ "extra": { "milpa": { "events": ["Acme\\Shop\\Event\\ShopEvents"] } } }
```

- **The floor moved**: `milpa/core >= 0.12` (where `DeclaresEvents` lives), and with it
  `milpa/runtime >= 0.14`, `milpa/plugin >= 0.17` and `milpa/live >= 0.23` — the versions whose manifests
  name their holders. `milpa/mcp-server >= 0.7` and `milpa/admin >= 0.16` do the same for the apps that
  install them.
- **The manifests read are `vendor/composer/installed.json`** — what Composer really resolved — plus the
  app's own `composer.json`, so an app declares the events IT dispatches the same way. Nothing is probed
  and no path is invented; an app without an `installed.json` answers from its dispatcher alone.
- **The dispatcher stays the authority.** It keeps the first declaration of a name, so an emitter that was
  really constructed is never overridden by its manifest, and asking twice changes nothing.
- **A new `warnings` list**: a manifest entry naming a class that is not autoloadable here, or one that is
  not a `DeclaresEvents` holder, comes back as `{package, class, why}` with `ok` still `true`. Its events
  are MISSING from the catalogue, which is exactly why it is said out loud instead of dropped — and no row
  is invented for it.

### `events:catalogue` — the house counts its own events; `house:context` gains a section

`events:catalogue` answers what this app's dispatcher was **told** exists against what it really
**dispatched** in this process (greenhouse decisions/0228), and `house:context` carries the same fold
compact under a new `events` key. Both read the dispatcher and nothing else — the manifest pass described
above came after this and declares TO that same dispatcher: the authority on «what events exist» is the
emitter, and the one place every dispatch passes through is the dispatcher.

- **The floor moved**: `milpa/core >= 0.11`, which is where the contract lives
  (`Milpa\Interfaces\Event\DeclaredEvents`, `EventDeclaration`). `MilpaEventDispatcherInterface` was
  **not** widened — a dispatcher either implements the new interface or is asked nothing.
- **An app on an older dispatcher is not broken, it is named.** `milpa/events < 0.4` implements no
  memory of what was declared or dispatched, so both answer `ok:false` with the dispatcher's class and
  the interface it lacks — never an empty list, which would read as «this app dispatches no events».
  `composer update milpa/events` to `>= 0.4` and the rows appear.
- **A name dispatched without a declaration is listed as debt**, with `declared: false` and `null` for
  everything only a declaration could say. Nothing is invented to fill the row out, and nothing is
  hidden for lacking one.

### Scoped plugin authoring

The host registers one `PluginAuthoringPolicy` as a tool `CallPolicy` and an `OperationBoundary`.
CLI, MCP and HTTP executions carry their current `ToolContext` into the runner; agent, sequence and
recipe drivers preserve it when opening the next door. `InvocationContext` remains attribution,
not permission. These contracts require `milpa/tool-runtime >= 0.17` and `milpa/console >= 0.20`.

A finite caller needs the exact scope `plugins.<Plugin>:write` to author that plugin. For example,
`plugins.Owned:write` permits writing `src/Plugins/Owned/` and `tests/Plugins/Owned/`. This follows
Permission's namespace/resource/action spelling; it does not expand roles, accept globs or assign
meaning to the experimental `plugin:Owned` string. Activation still needs its own authorization.

- `make`, `implement` and `edit` require a canonical plugin name. Implementations must currently
  use either one complete body or `implement`'s `mode=start`, `append`, and `finish` protocol.
  Each section still runs in a confined trial and must be promoted before the next call can use
  it. Parts remain beside the scaffold as `.php.milpa-part`, inside the same plugin write set;
  they never replace executable PHP until `finish` passes the existing verification gate and its
  trial is promoted. After a successful multipart stage changes only that part, the resident's
  next tool offer contains only `sandbox_promote`; the full catalogue returns only after that
  exact workspace reports domain success. Transport success alone, a failed promotion, or a
  different workspace leaves the offer narrowed. Revocation also blocks promotion of pending
  parts.
- `test` requires a relative path under `tests/Plugins/<Plugin>/`. Tests and verifier subprocesses
  run in the same write boundary, with read-only root/vendor, private trial state and temporary
  storage, an ephemeral PHPUnit cache, and unshared network/PID namespaces. Missing confinement
  refuses execution; it never falls back to writing the host.
- Trial stdout and stderr are drained together, so a verbose warning cannot block the child
  behind an unread pipe. Both channels and the exit status are retained, including output
  produced before the existing trial deadline kills an unfinished process.
- A failed native `test` stays unsuccessful. Its error text is JSON with schema
  `milpa.trial-test-failure/v1`, `ok: false`, `ran_in_trial: true`, `applied: false`, the
  workspace, `trial_exit`, the original structured `output` (or `null`), and separate `stderr`.
  This survives the tool channel's exception and the durable session record. Missing output
  does not imply a PHPUnit verdict; unknown producer counts remain unknown. Invalid UTF-8 in
  diagnostics becomes the Unicode replacement character. Direct `ToolResult.data` consumers
  keep the original producer data. No promotion instruction is added to failed tests.
- A successful trial is a proposal. `sandbox:promote` and `sandbox:undo` judge every affected file
  against the authority of the current call before writing the first one. Mixed resource exports,
  traversal and symbolic links refuse as a whole. A saved trial never saves permission to export.
- The diff compares the trial copy with its original host manifest. Changes made only in the host
  are not trial edits; stale checks separately reject conflicts on files the trial actually changed.
  This lets a current regrant authorize a pending trial without overwriting the enrollment ledger.
- Other mutating operations with empty declared scopes refuse finite callers. The agent's session
  bookkeeping declares `agent:run`. The local `*` mode keeps its existing behavior.

This confines authoring writes, including code run by a verifier. It does not isolate a local shell
owner, hide readable files, make already activated host plugins untrusted, or provide transactional
isolation against external writers. Authoring a plugin and activating its code are separate steps.

### 0.120.0 — driving the agent requires `agent:run`; the passkey session is a principal

The four operations that drive the agent — `agent`, `skill:invoke`, `agent:goal`, `agent:mode` — now declare
`scopes: ['agent:run']` (greenhouse decisions/0208). Over HTTP the policy is consulted where before it was
not: an **anonymous `POST /agent` now answers `401`**, and an authenticated actor without the scope `403`.
The CLI now checks declared operation scopes when `MILPA_TOKEN` presents a verified identity (since the
release after 0.220.2 whatever scopes it declares, none included — see above). It uses the same `PolicyGate::authorizeScopes` judgement as the agent door, before
asking for a signature or session consent. Consent cannot supply a missing scope; a sufficient scope
does not replace consent. This requires `milpa/tool-runtime >= 0.16`.

With `--sign`, the current verified GPG signer also carries its recognized scopes into the shared
gate and delegated tools. The enrollment ledger takes precedence over static policy: revoked entries
have empty authority, and an unreadable ledger refuses. A key never recognized retains the existing
local bootstrap behavior. An explicit signature authenticates read operations as well; a stored
session owner never supplies that authority. When a token and signature are both presented, their
scopes intersect, so signing cannot widen the token.

HTTP agent turns additionally require `milpa/console >= 0.19`: the authenticated request's tool
authority travels separately from `InvocationContext`, through the runner to the agent's governed
door. A passkey or Bearer caller keeps its own scopes, including an empty list; the server's
`MILPA_TOKEN` cannot replace them. A web turn missing that authority refuses before calling a model.
Absent and invalid tokens retain the local process’s `*` default (greenhouse decision
0311) — a token minted with no scopes retained it too until 0.220.2, and holds nothing since the
release after it (see above); finite callers are additionally subject to the plugin authoring policy below. MCP over stdio
also retains its `*` context. An MCP client that authenticates as a principal of its own needs `agent:run`
for `skill:invoke`, `agent:goal` and `agent:mode`, as it already did for `agent:sessions` and `agent:show`.
The `*` wildcard an `identity:bootstrap` root holds keeps admitting. An app that exposes any of the four
in `config/http.php` — by name, or through `expose: ['*']`, which includes them — without an
`OperationHttpPolicy` now refuses to boot, as it does for every scoped operation.

- Tokens: mint them with the scope — `php coa token:new desktop --scopes=agent:run` (add `agent:read`
  / `agent:answer` for the session reads and the gate answers, as before).
- Passkeys: enroll them with it — `php coa identity:enroll --fingerprint=<credential id> --scopes=agent:run --sign`
  (repeat `--scopes` for `milpa.admin` if the same key opens the panel).
- The session itself: `PasskeyPlugin` now registers `PasskeySessionMiddleware` (also as the container's
  `AuthContextFactory`), and it only counts once `public/index.php` composes it after `AuthenticateMiddleware`
  — existing apps copy the new composition from `milpa/framework`'s `public/index.php` (see *The session
  on the operations surface* above). Without that line the passkey cookie keeps opening the panel only.
  A house without `milpa/data` also needs its `OperationHttpPolicy` registered with `milpa/auth` alone
  (the skeleton's `config/boot.php` now does, through `App\Http\IdentityWiring`): a policy gated on the
  token store leaves the cookie-only house with no policy to consult, and a scoped operation exposed
  in `config/http.php` refuses to boot.

### 0.119.0 — the identity ledger keeps history

`storage/identity/enrollments.json` is a ledger of **facts**, not of state (greenhouse decisions/0207).
Enrolling a key that already has an entry — revoked or live — no longer overwrites it: the state it
replaces is pushed onto the entry's `history` list (most recent last) and the new `{scopes, authorized_by}`
becomes the live state, so a revocation is never erased by the recognition that follows it. Re-enrolling a
revoked key is allowed, under the same signed, rooted authority as enrolling. `identity:enroll` now says
what it did: `history_entries` (prior states kept for the key; `0` on a first enrollment) and, when the
standing entry was revoked, `previously_revoked_by`. Reads are tolerant: a ledger written before reads
identically, `scopesFor` (live state; revoked → `null`) and `isEmpty` (sealed by any entry) keep their
contracts, and `history` appears the first time a key is re-written. No migration. And a write the store
cannot make — the file cannot be opened, the disk refused the bytes, or the ledger holds content the store
cannot read — is refused rather than reported on: `identity:enroll`, `identity:revoke` and
`identity:bootstrap` answer `ok: false` naming the cause, nothing is written over unreadable content, and
such content is not a greenfield for `identity:bootstrap`.

### 0.118.0 — `PasskeyPlugin` refuses to boot without `milpa/auth`

A `PasskeyPlugin` listed in `config/plugins.php` while `milpa/auth` is not installed used to boot
quietly and mount nothing; a panel naming `PasskeyGateMiddleware` then answered a `500` that blamed
nothing (greenhouse evidence/0519). Now `boot()` throws a `RuntimeException` that names the fix:

```bash
composer require milpa/auth      # or remove the plugin from config/plugins.php
```

No behaviour changes for a house that has the package. The sign-in, enrollment and intent pages also
say when a browser extension replaced the WebAuthn API on the page, before waiting on it.

### 0.45.0 — `capabilities:enable --dry-run` requires a signature

`--dry-run` used to run without consent. It no longer does: the rehearsal now carries the full
operation's ceiling, so it asks like any other governed effect.

```bash
# before
coa capabilities:enable milpa/devtools --dry-run

# now
coa capabilities:enable milpa/devtools --dry-run --sign
```

The exemption came from a **descent** — a declaration that the rehearsal reaches no further than the
disk — and it was switched off because nothing could check it. The claim rests on the network, and
the network here is observed by difference, which cannot tell *does not reach out* from *reaches out
and swallows the error*. A ceiling lowered by a promise nobody can verify is worse than the nuisance
of asking. The descent returns when it can be certified.

`--dry-run` still does exactly what it did; only the exemption is gone.

## License

Apache-2.0 · © Rodrigo Vicente — TeamX Agency

---

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=app-runtime)**.

### Review a screen before activation

With `LivePlugin` enabled and `live.secret` configured, `/live/review` lets an
identified reviewer create immutable screen revisions, compare their baseline and
proposal, try the proposed screen, activate the exact revision, and restore its
baseline. Reload an active page to load its new declaration. Existing open tabs
keep their signed view until reloaded; activation does not replace application code.

The operations `screen:draft` (`name`, `type`, `props`), `screen:review` (optional
`revision`), `screen:promote` and `screen:rollback` (required `revision`) use the same
revision service. They declare `milpa:component:screen-review:draft`, `:read`,
`:promote` and `:rollback` respectively. The review page requires `:read`; its
buttons enforce the corresponding action scopes. The component wildcard `:*`
grants all four in the component UI; assign the explicit scopes above to operation
callers. A shareable review URL is `/live/review?revision=<id>` under the
configured live route. Identity and scopes are still required.

`type` may be a word of the house (`component:define`), with its inputs as `props`. The
revision keeps the tree the word stands for and the word itself, so an activated screen
still follows its word, and restoring the baseline brings back the word it had. The
preview compiles the word for whoever looks at it, as the page does. It opens no data of
the app: what a `source` would read is left empty. Every part of the tree needs a preview,
also a part only some readers see: otherwise the draft is refused with
`preview_not_configured`. Teaching a word again changes the app's configuration, so its
earlier revisions answer `build_changed`. Where a screen is mounted is not part of a
proposal: activation and restoration leave its route as it is.

The resident agent creates revisions in the host's review store. These three
revision mutations use their own lifecycle instead of the generic file trial;
scope and consent checks still apply. A scoped launch grant such as
`--grant=screen_draft:name=todos` can consent to proposals for that screen without
granting activation. Reading a generated revision does not require its hash to
have appeared in the original request. Plugin authoring and `screen:declare`
retain their existing trial routing (Greenhouse 0330).

Apps explicitly opt component types into `ScreenPreviewRegistry` during plugin
boot. A factory receives a `PreviewEnvironment` containing the immutable revision
ID, an isolated codec, and empty component and renderer registries. It must build
its complete component graph and HTML renderers with that codec and separate
persistence/effect collaborators. No active registry or renderer is used as a
fallback. See Greenhouse's complete ToDo example for an implementation with a
separate SQLite file per revision and private records per principal.

Preview is a trusted application factory boundary, not an operating-system sandbox
for arbitrary PHP or external services. Preview actions still require the component's
normal scopes. Test records are never copied to active storage. Revisions and their
test stores remain under the app's ownership; this release does not delete them
according to a retention policy.

Revisions live under `var/screen-drafts`; each file is addressed and verified by its
canonical content hash. Activation compares the reviewed baseline under a file lock,
then atomically replaces only that screen's declaration. The app's `src`, `config`,
`public` and `composer.lock` fingerprint must still match. Dependency selection is
bound through the lock; edits made directly inside `vendor` are outside this guard.
Changing app PHP, configuration, assets or dependencies requires creating a new
revision. Malformed active declaration stores are refused instead of overwritten
as empty stores. Promotion and restoration change screen declarations only, never
PHP, migrations, or application records. Greenhouse decision 0329 defines this cut.

### Observed progress

Native trial calls record a host observation of the file changes made by that execution, separate
from the operation's permission ceiling. The session links that observation to its tool call;
repeated content in another trial does not create new progress. Promotion has a separate application
identity. A successful native `test` contributes behavioral evidence for its selector and input tree,
Changing only the timeout does not create another proof.

A known empty observation does not reset recovery. An unavailable observation neither clears a
pending recovery nor proves its window exhausted. Older producers without observations retain the
legacy session interpretation. This protocol requires `milpa/agent >=0.46` when the optional agent
capability is installed (greenhouse decisions/0346, evidence/0663).

A completed native trial with failed assertions can separately produce a diagnostic identity when
its copied inputs remain unchanged. This is not positive test evidence. The identity binds the
normalized relative test selector and copied input bytes; another workspace, timeout, output text
or equivalent relative path spelling cannot make it new. Repeating it does not reset progress
again. Unexecuted tests, assertion-free runs, infrastructure errors, absolute selectors and
unobserved or changed inputs produce no diagnostic identity. Permissions, verification claims and
screen activation remain separate (greenhouse decision0429/evidence0751).

With trials enabled, native agent `screen:draft` calls also observe the screen revision store
before and after execution. A successful result must identify a verified stored record matching
the requested name, type and normalized props. Artifact identity describes the screen name,
baseline, definition and app build; revision IDs, timestamps and nonces remain storage metadata.
Saving those same values again, including values present before this session, contributes no new
artifact. Map order and the native default screen name do not make a proposal new.

Each save still creates its own immutable revision and review link. Draft observation supplies no
test evidence, diagnostic, UI validation or activation approval. Missing observations and
unverifiable results remain unknown; scopes and permission gates continue to govern the call.
Historical calls without observations retain their existing interpretation. This observation is
scoped to the agent's trial-aware registry, not manual CLI calls or agents with trials disabled
(greenhouse evidence0777).


### Trial input freshness

A repeated call reuses its trial plan only while the copied host inputs still match the original
manifest. Source additions, edits, deletions and undo renew the plan; top-level `var/`, live-mounted
`vendor/` and `.env` are outside that copied-input comparison. `TrialWorkspace::hasCurrentInputs()`
checks all copied inputs, while `stale()` continues to check only a proposal's promotion targets.

Renewal retains the old workspace and pending diff under the existing 24-trial retention bound;
it never rebases or promotes that proposal. Unreadable baselines cannot establish freshness.
This does not provide an atomic snapshot against concurrent host writers or change the independent
repeated-failure guard. Greenhouse decisions/0347 and evidence/0664 measure the native path.

## Read a candidate before continuing

`candidate:state` reads a single-file `edit` or `implement` candidate from the session's native
receipts and current files. It is offered by `AgentOperations` when the `agent` capability is
installed; no model connection or extra app provider is needed. The operation requires
`agent:read` and declares read-only effects.

A verified multipart `implement` finish remains one candidate when its complete report changes
the declared PHP file and deletes that file's `.milpa-part` sibling. The staged baseline must
contain exactly the final PHP bytes, and promotion must consume the sibling. Other deleted
files, unfinished parts, altered inputs or a reappearing staging file do not qualify. The
reader retains the complete promotion receipt; it does not grant activation or human approval.

```bash
php bin/coa candidate:state --session=repair-session --workspace=w1234567890abcdef --json
```

The same projection is available to PHP consumers:

```php
use Milpa\AppRuntime\Agent\CandidateState;

$state = CandidateState::read($appRoot, $sessionStore->stream($sessionId), $workspaceId);
```

Pass an absolute, resolved application root and the trusted session stream. The projection returns
`pending`, `promoted`, `contradicted` or `indeterminate`, with a reason, the candidate path/hash
when known, and references to the producing events and physical receipts. It reads again on each
call; it has no durable state or cache of its own.

A pending candidate has a matching trial copy and current copied-input baseline. A promoted
candidate has an exact promotion receipt, matching host bytes and a collapsed copy. A contradiction
or insufficient evidence offers no continuation. `verification.scope=producer_declaration`
preserves what the producer reported: syntax/conformance alone does not become behavior acceptance.

`authorization` is always `not_evaluated`. When present, `next` describes the existing
`sandbox:promote` operation and its workspace, with `requiresRecheck=true`. Re-read immediately
before proposing it through the normal governed runner. The read neither grants permission nor
reserves future bytes; the normal native gates still decide execution. Reading through the agent
continues to record ordinary tool-call events.

This contract covers one added or modified file. Pending reads use the native copied-input domain;
promoted reads cover the files recorded in the baseline, not later added inputs, vendor or the
process environment. It does not certify all execution dependencies, test/review acceptance or
readiness to deploy. Evidence: greenhouse decisions/0375–0376 and evidence/0692–0693.


## Join candidate, test and screen evidence

`acceptance:evidence` is an `agent:read` operation offered with the agent capability, without a
model connection. It joins the candidate's native receipts and current files, the latest test
attempt in that session, and its latest immutable screen review. The caller supplies the question:

```php
use Milpa\AppRuntime\Agent\AcceptanceEvidence;
use Milpa\AppRuntime\Web\ScreenDrafts;

$evidence = AcceptanceEvidence::read(
    $appRoot,
    $sessionStore->stream($sessionId),
    $candidateWorkspace,
    ['path' => 'tests/Plugins/Owned', 'filter' => ''],
    ['name' => 'focus', 'type' => 'focus-counter'],
    $container->get(ScreenDrafts::class),
);
```

Pass the host's configured `ScreenDrafts` service; pass `null` when unavailable. The native
operation uses that same service and SDK. Its arguments are `session`, `workspace`, `test`
(the exact path/filter object) and `screen` (name/type, optionally an exact `definition`).
The workspace is the **edit/implement candidate**, not the later test workspace.

Catalogue queries (`screen_review` with `{}` or `{"revision":""}`) do not replace the latest
directed review. The collector and receipt join select by request intent, never success: a
later failed or malformed directed attempt stays relevant and cannot recover an earlier green
result. A catalogue alone supplies no exact review. Current files and the selected revision
are still re-observed; catalogue queries do not freeze evidence freshness.

The versioned `milpa.acceptance-evidence/v1` result distinguishes `current_evidence`,
`historical_evidence`, `failed`, `incomplete` and `indeterminate`. Test outcome, `ran`, known
counts, actual scope and `coversRequestedScope` remain separate: a failed or filtered attempt
does not stand for the entire requested suite. Unknown counts stay `null`, and zero stays zero.
Changing copied inputs invalidates failed evidence as well as passing evidence. The reader
uses complete durable receipts, not a model-window preview, and re-observes current files.

Full output and stderr remain in the session stream. `test.receipt` identifies the original
`session.tool_called` result by `toolCallSeq`, character count and SHA-256 of its UTF-8 bytes.
This compact projection preserves the verdict without repeating the diagnostic; it is not a new
receipt store or a guarantee that arbitrary user-supplied screen definitions fit every model window.
A refusal without a trial remains indeterminate and does not acquire a PHPUnit verdict.

`authorization=not_evaluated` and `humanApproval=not_recorded` are unconditional. A screen review
is a read, not human acceptance. This does not activate a screen, deploy, certify browser behavior,
lock future bytes, or certify execution inputs outside the native copied files and screen build.
Concurrent changes can invalidate any later action. Output bytes that cannot be reconstructed
exactly from the native runner's JSON record plus LF remain indeterminate; extra stdout is not
silently normalized away. Evidence: greenhouse decisions/0381 and evidence/0698.

## Declare expectations before selecting a delivery candidate

An agent invocation can declare `expectation` with an exact test path/filter and screen target,
before the session records its first turn or model/tool activity:

```sh
php bin/coa agent --session=focus --prompt='Build the focus screen' \
  --expectation='{"test":{"path":"tests/Plugins/Owned","filter":""},"screen":{"name":"focus","type":"focus-counter"}}'
```

The native `session.delivery_expected` event records canonical target bytes, their digest and the
observed caller provenance. Omission retains it; an identical repetition is idempotent. A changed
or late expectation is refused before session mutation or provider access. SDK invocation accepts
the same object; HTTP carries its JSON string, as declared by the operation schema.

Once a native edit/implement candidate has been promoted, pass its workspace as
`deliveryCandidate` on a later `agent` invocation. The runtime derives its artifact and exact
producer from `CandidateState`, then records `session.delivery_declared` with the expectation
reference and candidate bytes. It never takes the expected coverage from the executed test.
An unbound expectation keeps closure unverified. Binding, repetition and omission grant no
permission or human approval, and a different candidate requires a new session.

Trusted SDK callers can inspect without writing:

```php
use Milpa\AppRuntime\Agent\{DeliveryExpectation, DeliveryScope};

$expected = DeliveryExpectation::read($sessionStore->stream($sessionId), $sessionId);
$proposed = DeliveryScope::forCandidate(
    $appRoot, $sessionStore->stream($sessionId), $sessionId, $candidateWorkspace,
);
```

`DeliveryExpectation::record()` and `DeliveryScope::recordCandidate()` write through a native
`EventStoreInterface` with an `ObservedExecutor`. They are trusted caller APIs, not model-callable
tools; a model's JSON answer is never an expectation. `recordCandidate()` re-reads native files
and events rather than accepting the proposed observation as evidence.

Each model leg receives the current session's recorded expectation and delivery declaration in
its system context, read through the same validated native folds. The first declaration is
available before the first provider call; continuing without those fields re-reads the durable
records. Switching sessions or entering a child reads that session's own stream. Sessions without
either declaration receive no delivery section.

For `screen:draft`, the caller's validated screen name resolves target selection only.
If the proposed name differs and no current, standing or confirmed human intent names it,
the gate records `delivery_target_mismatch` as a failed call and returns an argument error to
the tool loop. It neither creates a draft nor rewrites the arguments or opens a human question.
The tool stays available for a separately proposed correction, subject to the usual scope,
consent and repeated-failure checks. Missing or invalid expectations and other operations keep
their existing gate behavior; a declaration never authorizes activation.

This context is caller-supplied data, not instructions, permission, approval or current verification.
A null delivery means no candidate is bound. A recorded binding identifies its original producer
and artifact digest; it does not certify current file bytes or passing tests. Continue to use native
candidate and acceptance evidence operations to verify current state. Greenhouse0408/evidence0726
measures this transmission independently from model answers.

Complete legacy `delivery` declarations retain their existing behavior in sessions without an
expectation. Do not mix the two paths. Readers reject missing expectation links, changed criteria,
or a different producer behind a bound workspace. Current physical evidence is still sampled by
`AcceptanceEvidence`; the binding is not a transaction, filesystem lock or session-owner policy.
Evidence: greenhouse decisions/0403 and evidence/0721.

For a screen written across several artifacts, add `members` to the expectation **before**
execution. It is a unique list of at most 32 exact relative paths, normalized as a sorted set:

```json
{
  "members": ["src/Plugins/Owned/Services/TodoBoardRenderer.php", "src/Plugins/Owned/Services/TodoItemRenderer.php"],
  "test": {"path": "tests/Plugins/Owned", "filter": ""},
  "screen": {"name": "todos", "type": "todo-board"}
}
```

Select a current promoted member using the same `deliveryCandidate` input. The SDK also binds
each member's latest native producer, artifact digest, baseline digest and complete promotion
receipt digest. Every producer must follow the expectation. These bindings survive rehydration
and cannot be replaced. Legacy `delivery` cannot introduce composition members.

An earlier member may have historical execution inputs because another member was written later.
Its retained artifact and promotion receipt do not make that old candidate current: `CandidateState`
keeps its original freshness checks. Composition acceptance instead requires every retained member
to appear with identical bytes in a later native test's preserved inputs, along with the exact
requested test path/filter and current screen review. Closure relates each producer to exactly one
recorded artifact and retains all other work obligations, red judgments and later mutations.

This proves the declared test ran against those members; it does not prove that the tests cover
every UI behavior. It grants no activation authority, human approval or browser verification.
Omitting `members` preserves the single-artifact contract.

## Run termination and closure

The `agent` result includes `termination: {reason, receipt}` for attempts that reach the model
invocation. The same observation is appended as `session.run_terminated` when a session event
store is available. Reasons come from `milpa/ai-gateway` 0.25.0's base loop; `unknown` means the
current invocation has no proven producer observation. Answer text never supplies the cause.

Closure is derived only for a current `final_answer` with no pending session question. Refusal,
confirmation, blocking, exhaustion, stalled progress, declared house debt, invalid response and
exceptional exits cannot derive a closure. A genuine final answer may still have `paused: true`
if the host recorded a question; it has no closure. A final cause alone certifies no completed
work, permission or approval: the existing recorded-work verdict remains the judge.

A gateway with context-budget termination can return `context_budget_exhausted` after a completed
step. The SDK exposes `contextExhausted: true` and persists the same estimated-budget receipt in
`session.run_terminated`. This is not a pending human question and produces no closure. An invoker
may continue the same session with its existing delivery criteria and authority under a finite
total request budget. Nothing retries or resumes automatically, and a continuation does not reset
the durable progress history. The partial progress window and pending recovery are checkpointed
before the termination event, then restored in the next process. A missing or malformed checkpoint
refuses continuation instead of silently granting a new preparation quota. Other termination
causes keep the previous new-run accounting. An impossible initial input and provider failures retain their
original failure cause; older gateways remain compatible.

The protected `ask()` and `orchestrator()` signatures remain unchanged. Overriding the factory
while preserving the base `ask()`, orchestrator `run()` and `termination()` methods retains
provenance. Replacing any of those three methods yields `unknown`, even if a previous base run
left an observation. A reused producer must emit a new observation in the current invocation.
Older stale vendors without the API also yield `unknown`; Composer requires gateway >=0.25
when that optional capability is installed. Early refusals before `ask()` emit no run observation.

### Explicit MiniMax-M3 generation mode

Set `agent.minimaxThinking` to `disabled` or `adaptive` to select the corresponding
MiniMax-M3 mode. Omit the key to retain provider defaults. Invalid modes and unsupported
models/providers fail before generation. Explicit configuration also refuses an older
gateway or agent intake that cannot transport and record it. Both ordinary work and
structured diagnostic loops apply the same profile. This does not change authority,
tool availability, token limits or acceptance criteria. See Greenhouse evidence 0831.

### Explicit Ollama Cloud reasoning effort

Set `agent.ollamaReasoningEffort` to `low`, `medium`, `high` or `max` to send Ollama Cloud's
OpenAI-compatible `reasoning_effort` option. Omit the key to retain the model's default.
Invalid values and gateways without the profile refuse before generation. The setting changes
generation effort only; it does not change tools, authority, token limits or acceptance criteria.

### Explicit OpenAI chat-template thinking

Set `agent.openAiThinking` to `false` or `true` only when the configured OpenAI-compatible endpoint
supports llama.cpp's `chat_template_kwargs.enable_thinking` option. Omit the key to retain the
endpoint's default. Invalid values and gateways without the explicit transport refuse before
generation. This switch changes model generation only; it does not change tools, authority, token
limits or acceptance criteria.

Ordering prerequisites complete only after a successful dispatch and an affirmative `ok` when the operation declares one. Failed results, pending confirmation and known incomplete results remain pending across session reloads. Legacy complete results without an `ok` declaration retain their dispatch outcome; this does not judge the quality of a plan or guide (Greenhouse 0833–0834).

### Session-local agent tool projection

Each ordinary agent invocation projects its session notebook, HouseDebt and
delegation tools into a local copy of the native kernel registry. Reusing one
`AgentOperations` instance across sessions therefore does not reuse the previous
session's closures. Application registrations keep their name precedence,
definitions and callbacks; native policy, confirmation, rate-limit and event
services remain shared. Explicit private child registries retain their existing
seed boundary. Measured with A→B→A invocations in Greenhouse evidence/1246.

### Caller-owned finite report tasks

Trusted PHP host code may opt one session into a finite report criterion:

```php
use Milpa\AppRuntime\Agent\CallerReportTask;

$task = CallerReportTask::failedReadOnlyAttempt('report-session', 'task-1', 'probe');
$result = $operations->runReportTask(
    ['session' => 'report-session', 'prompt' => $instructions],
    $task,
    $invocationContext,
    $toolAuthority,
);
```

`$operations` is this app's `AgentOperations` instance. The entry uses its native
factory, session lifecycle, tool registry and permission gates. The host supplies
instructions and existing invocation/tool authority; choosing this criterion grants
no tool permissions. It is a PHP capability of trusted application code, not proof
of human identity. No command, HTTP field, prompt or model tool selects the criterion.

The criterion accepts only an exact `{"finding_id":"<64 lowercase hex digits>"}`
answer referring to one native `environment` / `tool_error` HouseDebt report of
exactly one failed readonly call to the selected tool. Its sealed call reference
must match, and the latest model input in the current invocation must contain one
correlated `HouseDebtRead` findings request/reply delivering that report. Provider
call IDs and sealed house call receipts are different identities. A host tool name
override keeps its normal precedence; shaped output without native evidence cannot
satisfy this criterion. Acceptance establishes that finite report relation, not
truth of the agent's testimony, repair, material progress or verified work closure.

Declare before the session's first execution. Session, logical task ID, target tool
and criterion are immutable in the durable stream. To resume after interruption,
call this entry again with the identical task; the original attempt/report remains
eligible, but readback must be delivered in a fresh input. A second target attempt
violates exactly-one. Ordinary invocation cannot downgrade an already declared
session. Diagnostic/delivery contracts cannot be combined with this criterion.
Nested entries are refused, and active binding clears even after exceptions.

An accepted durable judgment consumes the task **before** the caller receives its
result. A lost result therefore cannot be retried as a new acceptance. This is
conservative consumption, not guaranteed delivery. A new logical task needs a new
session; trusted host code must reconcile uncertainty explicitly.

This opt-in requires installed stable `milpa/agent >=0.53.4 <1.0`,
`milpa/ai-gateway >=0.42.0 <1.0` and `milpa/event-store >=0.4 <1.0`. Agent 0.53.4
preserves the native call metadata the judge needs. Missing/older packages or an
unrecognized development version return `report_task_dependency` before session
access. Composer's installed normalized versions are the compatibility source of
truth; metadata is not package authentication. The dependencies remain optional,
and ordinary agent operations retain their existing compatibility floor.

Measured on fresh published consumers in Greenhouse E1248, following the E1244 LAB
candidate and the E1246 ordinary invocation-registry repair. No general task DSL,
remote caller authentication or resident rollout is introduced.
