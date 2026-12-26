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

namespace Milpa\AppRuntime\Standing;

use Milpa\AppRuntime\Operations\Conditions;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Identity\FileEnrollmentStore;
use Milpa\AppRuntime\Identity\IdentityKey;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Command\Standing\Canonical;
use Milpa\Command\Standing\GrantCondition;
use Milpa\Command\Standing\GrantState;
use Milpa\Command\Standing\NamedCall;
use Milpa\Command\Standing\StandingGrant;
use Milpa\Console\OperationBoundary;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\SignatureVerifier;

/**
 * The acts on a standing grant: give one, restore one, withdraw one, stop one, and read the book
 * (greenhouse decisions/0615).
 *
 * THE ASYMMETRY IS THE WHOLE DESIGN (greenhouse decisions/0613 §4).
 *
 *   · GROWING is a person's signed act, at the terminal, never through a surface a seat works through:
 *     `standing:grant`, `standing:reinstate`. The signature covers exactly that call — the whole document
 *     for a grant, the very suspension for a reinstatement — and is kept, to be verified again on every read.
 *   · SHRINKING is anyone's: `standing:suspend` asks for no signature and no scope, because stopping gives
 *     nobody authority. Its cost is accepted and written down: a faulty seat can hand every absorbed act
 *     back to the person. Nothing widens.
 *   · `standing:revoke` is a person's too — it is final, and a suspension already does the stopping.
 *
 * A house is born with no grant, and one where nobody gives one works exactly as it did.
 */
final class StandingOperations implements CommandProvider
{
    /**
     * @param string|null            $root     the house these act on; the kernel's own when none is handed in
     * @param SignatureVerifier|null $verifier who verifies what the book holds; gpg, with the keyring of this process, when none is handed in
     */
    public function __construct(
        private readonly DIContainerInterface $container,
        private readonly ?string $root = null,
        private readonly ?SignatureVerifier $verifier = null,
    ) {
    }

    /**
     * The five operations, each declared with its own effects.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        // What a person's act on a grant is: it decides what the house lets a seat do without asking.
        $personal = static fn (string $undone): EffectProfile => new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::Privileged, subject: Subject::Configuration, rollbackContract: $undone);
        $signed = ['signed-by-a-person' => 'the call carries the signature of a person this house recognizes, over exactly these arguments'];
        $id = ['type' => 'string', 'description' => 'The id of the grant, as `standing:granted` shows it'];

        return [
            new Operation(
                name: 'standing:grant',
                description: 'Give a standing grant: the seats it names repeat the operations it names without asking — under its ceiling, on measured content, while its falsifier stays quiet. A person\'s signed act (greenhouse decisions/0615)',
                handler: fn (array $input): array => $this->grant($input),
                inputSchema: ['type' => 'object', 'properties' => [
                    'grant' => ['type' => 'string', 'description' => 'The grant, as one JSON object: id, to, covers, ceiling, conditions, undo, falsifier and, optionally, supersedes and expires_at'],
                ], 'required' => ['grant']],
                mutating: true,
                requiresConfirmation: true,
                scopes: [StandingBook::AUTHORITY],
                surfaces: ['cli'],
                effects: $personal('`standing:revoke` with the id of the grant; what was done under it stays done'),
                preconditions: Conditions::of($signed + ['grant-can-be-given' => 'the document is one whole grant, under an id nobody used, over operations that can be lent']),
                postconditions: Conditions::of(['lends-after-a-sign' => '`standing:granted` shows it, and it lends nothing until its watcher gives a sign of life']),
                observableEvidence: 'the `digest` of what was signed, who gave it and when, as the book keeps them',
            ),
            new Operation(
                name: 'standing:reinstate',
                description: 'Lift a stop that names the very stop it lifts — a person\'s signed act (greenhouse decisions/0615, Option C). Of a standing grant, by `grant`; or of a WRITER the house stopped for its budget, by `writer`',
                handler: fn (array $input): array => \is_string($input['writer'] ?? null) && trim($input['writer']) !== ''
                    ? $this->restore($input)
                    : $this->decide($input, 'standing:reinstate'),
                inputSchema: ['type' => 'object', 'properties' => [
                    'grant' => $id,
                    'writer' => ['type' => 'string', 'description' => 'A writer the house stopped for its budget — a key, as `standing:granted` shows it, or a token\'s actor. Give this OR `grant`'],
                    'suspension' => ['type' => 'string', 'description' => 'The stop to lift, by the digest the house shows for it'],
                ], 'required' => ['suspension']],
                mutating: true,
                requiresConfirmation: true,
                scopes: [StandingBook::AUTHORITY],
                surfaces: ['cli'],
                effects: $personal('`standing:suspend` stops the grant again; a writer is stopped again only by its budget'),
                preconditions: Conditions::of($signed + ['stop-named' => '`suspension` names the very stop that stands']),
                postconditions: Conditions::of(['stands-again' => 'what was stopped stands again, and a grant lends only after a new sign of life of its watcher']),
                observableEvidence: 'who lifted it and when, as the book keeps them; `standing:granted` shows where the grant stands',
            ),
            new Operation(
                name: 'standing:revoke',
                description: 'Withdraw a standing grant for good — a person\'s signed act (greenhouse decisions/0615)',
                handler: fn (array $input): array => $this->decide($input, 'standing:revoke'),
                inputSchema: ['type' => 'object', 'properties' => ['grant' => $id], 'required' => ['grant']],
                mutating: true,
                requiresConfirmation: true,
                scopes: [StandingBook::AUTHORITY],
                surfaces: ['cli'],
                effects: $personal('a person gives another with `standing:grant`, under a new id: this one never lends again'),
                preconditions: Conditions::of($signed + ['grant-still-given' => 'the grant exists, and nobody withdrew or replaced it before']),
                postconditions: Conditions::of(['lends-nothing-more' => 'every act it covered is refused to the seats it named']),
                observableEvidence: 'who withdrew it and when, as the book keeps them; `standing:granted` shows it as revoked',
            ),
            // ANYONE THE HOUSE RECOGNIZES MAY STOP A GRANT — the seat that notices its own fault above all. It asks for
            // no scope because stopping gives nobody authority, and the house's policy lets it through for that reason
            // alone ({@see PluginAuthoringPolicy}). Not over HTTP: an operation with no scope is not served to a
            // caller nobody judged.
            new Operation(
                name: 'standing:suspend',
                description: 'Stop a standing grant: every act it covers is the person\'s again until a person lifts it. Anyone recognized here may ask — it only narrows (greenhouse decisions/0615)',
                handler: fn (array $input, ?InvocationContext $invocation = null, ?ToolContext $authority = null): array => $this->suspend($input, $authority),
                inputSchema: ['type' => 'object', 'properties' => [
                    'grant' => $id,
                    // No ONE type: a surface that checks arguments against this refused a stop whose reason was not a string
                    // (the sixth review, 6-L3), and a stop is never refused for its reason (D15). The door spells it.
                    'reason' => ['type' => ['string', 'number', 'boolean', 'array', 'object', 'null'], 'description' => 'What was seen, in words — it is what the person reads before lifting it. A stop lands without one, and the house keeps at most 256 characters of it'],
                ], 'required' => ['grant']],
                mutating: true,
                surfaces: ['cli', 'mcp'],
                effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Configuration, rollbackContract: 'a person lifts it with `standing:reinstate`, naming the `suspension` this call answers with'),
                preconditions: Conditions::of(['grant-still-given' => 'the grant exists, and nobody withdrew or replaced it before']),
                postconditions: Conditions::of(['lends-nothing-more' => 'every act it covers is refused to the seats it names, until a person lifts the stop']),
                observableEvidence: '`suspension` is the digest of the stop, as the book keeps it; `standing:granted` shows it',
            ),
            new Operation(
                name: 'standing:granted',
                description: 'The standing grants of this house: what each lends and to whom, where it stands and why, and what the house absorbed or refused under it (greenhouse decisions/0615)',
                handler: fn (array $input): array => $this->granted($input),
                inputSchema: ['type' => 'object', 'properties' => [
                    'grant' => ['type' => 'string', 'description' => 'One grant, by its id, with everything the book holds about it'],
                ]],
                mutating: false,
                surfaces: ['cli'],
                effects: EffectProfile::readOnly(),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function grant(array $input): array
    {
        $text = \is_string($input['grant'] ?? null) ? $input['grant'] : '';
        try {
            $grant = StandingGrant::fromJson($text);
        } catch (\InvalidArgumentException $refused) {
            return self::no($refused->getMessage() . ' — nothing was granted');
        }
        $granted = $this->signature('standing:grant', ['grant' => $text]);
        if (\is_string($granted)) {
            return self::no($granted . ' — nothing was granted');
        }
        $root = $this->root();
        $policy = $this->policy();
        $unjudged = PluginAuthoringPolicy::whyItDoesNotJudge($this->container);
        if ($root === null || $policy === null || $unjudged !== null) {
            return self::no('this house does not judge standing grants by every door: ' . ($unjudged ?? 'it has no place to keep them') . ' — nothing was granted');
        }

        $book = StandingBook::forRoot($root, $this->verifier);
        $unverified = self::unverified($book);
        if ($unverified !== null) {
            return self::no($unverified . ' — nothing was granted');
        }
        if ($book->record($grant->id) !== null) {
            return self::no("a grant «{$grant->id}» already exists in this house. What a person signed is never edited: a changed grant takes a new id and names the one it supersedes — nothing was granted");
        }
        $older = $grant->supersedes === null ? null : $book->record($grant->supersedes);
        if ($grant->supersedes !== null && $older === null) {
            return self::no("«{$grant->id}» supersedes «{$grant->supersedes}», and this house has no such grant — nothing was granted");
        }
        foreach ($grant->to as $seat) {
            if (IdentityKey::normalize($seat) !== $seat) {
                return self::no('write each seat\'s key as the house shows it — ' . IdentityKey::normalize($seat) . ' — nothing was granted');
            }
        }
        // TAKING A GRANT OUT OF THE WAY IS HELD TO THE STANDARD OF REINSTATING IT (greenhouse decisions/0615, «Lo que la
        // revisión encontró», 6): whoever supersedes answers for the seats of the grant it replaces, and when that
        // grant is suspended the new one names the very suspension it lifts.
        if ($older !== null) {
            if (\in_array($older->state, [GrantState::Revoked, GrantState::Superseded], true)) {
                return self::no(\sprintf('«%s» is already %s: there is nothing to supersede — give «%s» without «supersedes» — nothing was granted', $older->grant->id, $older->state->value, $grant->id));
            }
            $notTheirs = $book->notAPersonFor($granted->signer->fingerprint, $older->grant->to);
            if ($notTheirs !== null) {
                return self::no("«{$grant->id}» supersedes «{$older->grant->id}», and {$notTheirs} — nothing was granted");
            }
            if ($older->state === GrantState::Suspended && $grant->lifts !== $older->suspension) {
                return self::no(\sprintf(
                    '«%1$s» is %4$s (%2$s). A grant that supersedes it takes that stop out of the way, which is growing back: it names the stop it lifts — add "lifts": "%2$s" to «%3$s»%5$s — nothing was granted',
                    $older->grant->id,
                    (string) $older->suspension,
                    $grant->id,
                    $older->stopped ? 'stopped' : 'suspended',
                    $older->stopped ? '' : ' — or a person lifts it first',
                ));
            }
            if ($older->state !== GrantState::Suspended && $grant->lifts !== null) {
                return self::no("«{$grant->id}» says it lifts a suspension of «{$older->grant->id}», and no suspension stands on it — nothing was granted");
            }
        }

        $enrollments = new FileEnrollmentStore($root . '/storage/identity/enrollments.json');
        $warnings = [];
        $operations = [];
        foreach ($grant->covers as $act) {
            $operation = $policy->operationNamed($act->operation);
            if ($operation === null) {
                return self::no('this house has no operation `' . $act->operation->forCli() . '` to grant — nothing was granted');
            }
            $twice = $policy->answeredTwice($act->operation);
            if ($twice !== null) {
                return self::no($twice . '. One of them takes another name first — nothing was granted');
            }
            // A VERB OF A CAPABILITY BUILT IN THIS HOUSE IS NOT GRANTED (decided by Rod, 2026-10-12). What opens such
            // a verb to a seat is a person's admission of that verb (greenhouse decisions/0590), asked before any
            // grant is: a grant over it would be signed, written and listed, and would never lend — measured on a
            // real leg, where the seat was told to ask for the admission.
            $built = $policy->admissions()?->verb($operation->name);
            if ($built !== null) {
                return self::no(\sprintf(
                    '`%s` is a verb of «%s», a capability built in this house. What opens it to a seat is a person admitting that verb, not a standing grant: one over it would never lend — nothing was granted',
                    $act->operation->forCli(),
                    $built->capability,
                ));
            }
            $refusal = GrantableOperation::refusal($operation);
            if ($refusal !== null) {
                return self::no($refusal . ' — nothing was granted');
            }
            // What the operation IS today, written beside the grant: the day it is something else — an update, a
            // plugin registered again under the same name — it is not the operation a person granted.
            $pin = OperationPin::of($operation, $root);
            if ($pin === null) {
                return self::no(\sprintf('`%s` cannot be pinned: %s. A grant is given over what an operation is — nothing was granted', $act->operation->forCli(), (string) OperationPin::whyNot($operation, $root)));
            }
            $operations[$act->operation->canonical] = $pin;
            if (!$operation->effectCeiling()->isNoWiderThan($grant->ceiling)) {
                $warnings[] = \sprintf('`%s` can do more than this grant\'s ceiling allows: only calls whose arguments bring its effect under the ceiling will pass', $act->operation->forCli());
            }
            foreach ($grant->to as $seat) {
                $held = array_values(array_intersect($enrollments->scopesFor($seat) ?? [], $operation->scopes));
                if ($held !== []) {
                    $warnings[] = \sprintf('seat …%s already holds «%s» on its own: from now on this grant governs its calls to `%s` that the grant names', substr($seat, -16), implode('», «', $held), $act->operation->forCli());
                }
            }
        }
        // THE INSTRUMENTS AND THE WATCHER ARE WRITTEN DOWN TOO (greenhouse decisions/0615, «Lo que la segunda revisión
        // encontró», 4). A grant asks that something be MEASURED by an operation and WATCHED by another; under their
        // names alone, a softer one registered later measures green what the first measured red. So what each of them
        // is today is kept beside the grant, like the operations it covers.
        $instruments = [];
        foreach ([...array_map(static fn (GrantCondition $condition): array => [$condition->by->operation, \sprintf('condition «%s» is measured by', $condition->name)], $grant->conditions), [$grant->falsifier->watcher->operation, \sprintf('falsifier «%s» is watched by', $grant->falsifier->name)]] as [$named, $role]) {
            // WHAT MEASURES AND WHAT WATCHES IS ONE OPERATION, AND NOT A VERB BUILT IN THIS HOUSE (fourth review: M4, and
            // what it noted of this door — the second one is a PROPOSAL, not decided). Two operations under the name
            // are not one instrument. And a verb a seat's session built is run, before a person admits it, by
            // rehearsing it in a copy with no caller and no judge: what such a watcher says there, the house does not
            // hear — so a grant is not measured or watched by one, as it is not given over one.
            $twice = $policy->answeredTwice($named);
            if ($twice !== null) {
                return self::no(\sprintf('%s `%s`, and %s. One of them takes another name first — nothing was granted', $role, $named->forCli(), $twice));
            }
            $speaker = $policy->operationNamed($named);
            $built = $speaker === null ? null : $policy->admissions()?->verb($speaker->name);
            if ($built !== null) {
                return self::no(\sprintf('%s `%s`, a verb of «%s», a capability built in this house. Before a person admits it a seat only rehearses such a verb, in a copy where this house hears nothing: it does not measure or watch a standing grant — nothing was granted', $role, $named->forCli(), $built->capability));
            }
            // …NOR AN AUTHORING CALL. `make`, `implement`, `edit` and `test` run in a trial whose answer comes back
            // wrapped in the trial's own: what such a call says of a falsifier or of a candidate is not read there.
            if ($speaker !== null && \in_array(\Milpa\Console\McpProjector::toolName($speaker->name), PluginAuthoringPolicy::BUILD, true)) {
                return self::no(\sprintf('%s `%s`, an authoring call: it runs in a trial, and what it answers there is not read as a measurement or as a watcher\'s sign — nothing was granted', $role, $named->forCli()));
            }
        }
        foreach ($grant->conditions as $condition) {
            $instrument = $policy->operationNamed($condition->by->operation);
            $pin = $instrument?->instrumentDigest() === null ? null : OperationPin::of($instrument, $root);
            if ($pin === null) {
                return self::no(\sprintf(
                    'condition «%s» is measured by `%s`, and this house cannot use it as an instrument: %s. A condition nothing can measure does not fit in a grant — nothing was granted',
                    $condition->name,
                    $condition->by->operation->forCli(),
                    $instrument === null ? 'it does not exist here' : ($instrument->instrumentDigest() === null ? 'it does not say what it acts on, or its handler cannot be read' : (string) OperationPin::whyNot($instrument, $root)),
                ));
            }
            $instruments[$condition->by->operation->canonical] = $pin;
        }
        $watcher = $policy->operationNamed($grant->falsifier->watcher->operation);
        if ($watcher === null) {
            return self::no(\sprintf('falsifier «%s» is watched by `%s`, which this house does not have. A position nothing watches is not granted — nothing was granted', $grant->falsifier->name, $grant->falsifier->watcher->operation->forCli()));
        }
        $pin = OperationPin::of($watcher, $root);
        if ($pin === null) {
            return self::no(\sprintf('falsifier «%s» is watched by `%s`, which this house cannot pin: %s. It could not tell the day another watcher took its name — nothing was granted', $grant->falsifier->name, $grant->falsifier->watcher->operation->forCli(), (string) OperationPin::whyNot($watcher, $root)));
        }
        $instruments[$grant->falsifier->watcher->operation->canonical] = $pin;
        // WHERE A LEG RUNS WHAT SPEAKS FOR THIS GRANT IS SAID WHEN IT IS GIVEN (fourth review, H1; decided by Rod,
        // 2026-10-12: D14). An operation that mutates and lets nothing out of the house is run by a leg with trials on in
        // another process — confined in the house, or rehearsed in a copy — and from there this house takes only what
        // narrows. A person who names such an operation to measure or to watch is told what that means.
        foreach ($grant->conditions as $condition) {
            $instrument = $policy->operationNamed($condition->by->operation);
            if ($instrument !== null && $policy->runsElsewhereOnALeg($instrument)) {
                $warnings[] = \sprintf('`%s`, which measures condition «%s», is an operation a leg with trials on runs outside its own process: from such a run this house hears a no, and never a yes. A yes that counts for this grant is measured in the house\'s own process — at a terminal', $condition->by->operation->forCli(), $condition->name);
            }
        }
        if ($policy->runsElsewhereOnALeg($watcher)) {
            $warnings[] = \sprintf('`%s`, which watches falsifier «%s», is an operation a leg with trials on runs outside its own process: from such a run this house hears «fired», and never a sign of life. This grant lends only while its watcher is run in the house\'s own process — at a terminal — every %d s at most', $grant->falsifier->watcher->operation->forCli(), $grant->falsifier->name, $grant->falsifier->withinSeconds);
        }

        $line = [
            'grant' => $grant->id,
            'digest' => $grant->digest(),
            'payload' => $granted->payload,
            'signature' => $granted->signature,
            'fingerprint' => $granted->signer->fingerprint,
            'operations' => $operations,
            'instruments' => $instruments,
            // …and WHICH RECOGNITION of each seat, and of whoever signs, it is given over: a key that leaves the
            // house and is recognized again is not the one this grant lent to ({@see StandingBook}).
            'recognized' => $book->recognitions($book->givenOver($grant->to, $granted->signer->fingerprint)),
        ];
        // THE DOOR ANSWERS YES ONLY TO WHAT THE BOOK WILL HONOUR (the sixth review, 6-M5). It asked its own questions
        // of who signs, and the book asked others when it read the line: a grant was given, «ok: yes», that no reading
        // of the book would ever honour. So the line is read, before it is written, by what reads it afterwards.
        $unhonoured = $book->asItWouldBeRead($line);
        if ($unhonoured !== null) {
            return self::no($unhonoured . ' — nothing was granted');
        }
        try {
            $entry = $book->ledger()->append(StandingLedger::GRANTED, $line);
        } catch (\RuntimeException $error) {
            return self::no('nothing was granted: ' . $error->getMessage());
        }

        $watcher = $grant->falsifier->watcher->operation->forCli();

        return [
            'ok' => true,
            'grant' => $grant->id,
            'digest' => $grant->digest(),
            'granted_by' => 'key:' . $granted->signer->fingerprint,
            'at' => $entry['at'],
            'lends_to' => $grant->to,
            'covers' => array_map(static fn (NamedCall $act): string => self::spelled($act), $grant->covers),
            'conditions' => array_map(static fn (GrantCondition $condition): string => $condition->name . ' — measured by ' . self::spelled($condition->by), $grant->conditions),
            'watched_by' => self::spelled($grant->falsifier->watcher) . ', every ' . $grant->falsifier->withinSeconds . ' s at most',
            'supersedes' => $grant->supersedes,
            'next' => "It lends nothing until its watcher has given a sign of life: run `{$watcher}`. It cannot bound what a call spends — this house has no way to tell which operation spends.",
            'warnings' => $warnings,
        ];
    }

    /**
     * Lift a suspension, or withdraw a grant — a person's signed act over exactly this call.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function decide(array $input, string $operation): array
    {
        $reinstating = $operation === 'standing:reinstate';
        $nothing = $reinstating ? ' — nothing was lifted' : ' — nothing was withdrawn';
        $id = \is_string($input['grant'] ?? null) ? trim($input['grant']) : '';
        $suspension = \is_string($input['suspension'] ?? null) ? trim($input['suspension']) : '';
        $granted = $this->signature($operation, ['grant' => $id] + ($reinstating ? ['suspension' => $suspension] : []));
        if (\is_string($granted)) {
            return self::no($granted . $nothing);
        }
        $root = $this->root();
        $book = $root === null ? null : StandingBook::forRoot($root, $this->verifier);
        $unverified = self::unverified($book);
        if ($unverified !== null) {
            return self::no($unverified . $nothing);
        }
        $record = $book?->record($id);
        if ($book === null || $record === null) {
            return self::no("this house has no standing grant «{$id}»{$nothing}");
        }

        if ($reinstating) {
            if ($record->state !== GrantState::Suspended) {
                return self::no(\sprintf('«%s» is not suspended — it is %s%s', $id, str_replace('_', ' ', $record->state->value), $nothing));
            }
            if ($record->stopped) {
                return self::no(\sprintf(
                    '«%1$s» is stopped by a withdrawal or a replacement that does not hold today, and a reinstatement does not lift that: it would bring back what a signed act took away. Only a new grant that names it does — one that says "supersedes": "%1$s" and "lifts": "%2$s"%3$s',
                    $id,
                    (string) $record->suspension,
                    $nothing,
                ));
            }
            if ($record->suspension !== $suspension) {
                return self::no("the suspension that stands on «{$id}» is {$record->suspension}; a signature lifts the one it names and no other{$nothing}");
            }
            if ($record->fault !== null) {
                return self::no("«{$id}» is not honoured: {$record->fault}. Lifting its suspension would restore nothing; a person gives it again{$nothing}");
            }
        } elseif (\in_array($record->state, [GrantState::Revoked, GrantState::Superseded], true)) {
            return self::no(\sprintf('«%s» is already %s%s', $id, $record->state->value, $nothing));
        }
        $notAPerson = $book->notAPersonFor($granted->signer->fingerprint, $record->grant->to);
        if ($notAPerson !== null) {
            return self::no($notAPerson . $nothing);
        }

        try {
            $entry = $book->ledger()->append($reinstating ? StandingLedger::REINSTATED : StandingLedger::REVOKED, [
                'grant' => $id,
                'payload' => $granted->payload,
                'signature' => $granted->signature,
                'fingerprint' => $granted->signer->fingerprint,
                // …and WHICH RECOGNITION of whoever signs a reinstatement it is signed over: a person who leaves the
                // house and is recognized again does not bring back what they lifted ({@see StandingBook}).
            ] + ($reinstating ? ['suspension' => $suspension, 'recognized' => $book->recognitions([$granted->signer->fingerprint])] : []));
        } catch (\RuntimeException $error) {
            return self::no($error->getMessage() . $nothing);
        }
        $watcher = $record->grant->falsifier->watcher->operation->forCli();

        return [
            'ok' => true,
            'grant' => $id,
            'by' => 'key:' . $granted->signer->fingerprint,
            'at' => $entry['at'],
            'stands_as' => $reinstating ? 'in force' : 'revoked',
            'next' => $reinstating
                ? "It lends nothing until its watcher gives a sign of life again: run `{$watcher}`. A sign from before the suspension does not count."
                : 'It lends nothing from this moment. What the house absorbed under it stays absorbed.',
        ];
    }

    /**
     * A PERSON LIFTS A WRITER'S BUDGET STOP — a signed act that names the writer and the very stop it lifts (Option C,
     * decided by Rod, 2026-10-14). The budget is the writer's ({@see StandingLedger::spentBy()}); the house stops a
     * writer that spent it ({@see HouseStandingJudge::overspent()}), and a person starts its count again.
     *
     * Held to the standard of reinstating a grant: a person's signature, verified here and on every read, over the
     * writer and the stop; it lifts the stop that stands on that writer and NO OTHER, so a lift of an older stop does
     * not bring back a budget this one took away. Only a person may — stopping is anyone's, lifting is not — and the
     * gate asks for the word that recognizes identities before this handler runs, so a seat or a token cannot lift the
     * stop its own runs earned.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function restore(array $input): array
    {
        $writer = \is_string($input['writer'] ?? null) ? trim($input['writer']) : '';
        $suspension = \is_string($input['suspension'] ?? null) ? trim($input['suspension']) : '';
        $granted = $this->signature('standing:reinstate', ['suspension' => $suspension, 'writer' => $writer]);
        if (\is_string($granted)) {
            return self::no($granted . ' — nothing was lifted');
        }
        $root = $this->root();
        $book = $root === null ? null : StandingBook::forRoot($root, $this->verifier);
        $unverified = self::unverified($book);
        if ($book === null || $unverified !== null) {
            return self::no(($unverified ?? 'this house keeps no book of standing grants') . ' — nothing was lifted');
        }
        $stop = $book->ledger()->haltedAt($writer);
        if ($stop === null) {
            return self::no("no writer «{$writer}» is stopped for its budget in this house — nothing was lifted");
        }
        if ($stop !== $suspension) {
            return self::no("the stop that stands on «{$writer}» is {$stop}; a signature lifts the one it names and no other — nothing was lifted");
        }
        $notAPerson = $book->notAPersonFor($granted->signer->fingerprint, []);
        if ($notAPerson !== null) {
            return self::no($notAPerson . ' — nothing was lifted');
        }
        try {
            $entry = $book->ledger()->append(StandingLedger::RESTORED, [
                'writer' => $writer,
                'suspension' => $suspension,
                'payload' => $granted->payload,
                'signature' => $granted->signature,
                'fingerprint' => $granted->signer->fingerprint,
                // …and WHICH RECOGNITION of whoever signs it, so a person who leaves and is recognized again does not
                // lift what the stop they earlier were takes (as a grant's reinstatement is — {@see StandingBook}).
                'recognized' => $book->recognitions([$granted->signer->fingerprint]),
            ]);
        } catch (\RuntimeException $error) {
            return self::no($error->getMessage() . ' — nothing was lifted');
        }

        return [
            'ok' => true,
            'writer' => $writer,
            'by' => 'key:' . $granted->signer->fingerprint,
            'at' => $entry['at'],
            'stands_as' => 'in force',
            'next' => "«{$writer}» writes again, and its budget starts over: its runs, and the acts it is lent, are no longer refused for this stop.",
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function suspend(array $input, ?ToolContext $authority): array
    {
        $id = \is_string($input['grant'] ?? null) ? trim($input['grant']) : '';
        [$reason, $kept, $given] = self::reasonKept($input['reason'] ?? null);
        $root = $this->root();
        $book = $root === null ? null : StandingBook::forRoot($root, $this->verifier);
        $unverified = self::unverified($book);
        if ($unverified !== null) {
            return self::no($unverified . ' — nothing was suspended');
        }
        $record = $book?->record($id);
        if ($book === null || $record === null) {
            return self::no("this house has no standing grant «{$id}» — nothing was suspended");
        }
        if (\in_array($record->state, [GrantState::Revoked, GrantState::Superseded], true) || $record->stopped) {
            return self::no(\sprintf('«%s» is already %s: it lends nothing, and there is nothing to stop', $id, $record->stopped ? 'stopped, by what only a new grant lifts' : $record->state->value));
        }
        $by = $authority === null ? 'local-shell' : ($authority->principal ?? 'unknown');
        // …AND A KEY'S SECOND STOP OF WHAT IT ALREADY STOPPED IS THE SAME STOP: answered, and not written. Every call
        // of every seat reads the whole book, stopping asks for no word and no signature, and each stop used to add
        // a line: one seat, with nothing, made every command of the house die of the size of its book — the person's
        // own stop and withdrawal among them. What is bounded is the line; the stop is always heard.
        if ($record->state === GrantState::Suspended && \in_array($by, $record->stoppedBy, true)) {
            return [
                'ok' => true,
                'grant' => $id,
                'stands_as' => 'suspended',
                'suspension' => $record->suspension,
                'written' => false,
                'next' => "«{$id}» was already stopped by {$by}, and it still is: nothing was written. Only a person lifts it: standing:reinstate --grant={$id} --suspension={$record->suspension} --sign",
            ];
        }
        try {
            $entry = $book->ledger()->append(StandingLedger::SUSPENDED, ['grant' => $id, 'by' => $by, 'arrived' => HouseStandingJudge::arrived($authority), 'reason' => $reason] + ($given === null ? [] : ['reason_given' => $given]));
        } catch (\RuntimeException $error) {
            return self::no('nothing was suspended: ' . $error->getMessage());
        }

        return [
            'ok' => true,
            'grant' => $id,
            'stands_as' => 'suspended',
            'suspension' => $entry['hash'],
            'at' => $entry['at'],
            'next' => "Every act «{$id}» covers is the person's again. Only a person lifts it: standing:reinstate --grant={$id} --suspension={$entry['hash']} --sign",
        ] + ($kept === null ? [] : ['reason_kept' => $kept]);
    }

    /** How much of the reason of a stop the book keeps: every call of every seat reads the whole book. */
    public const REASON_KEPT = 256;

    /**
     * What the book keeps of the reason of a stop, and — when that is not the reason as it came — what to tell
     * whoever stopped.
     *
     * A STOP IS NEVER REFUSED FOR ITS REASON (fourth review, M3; decided by Rod, 2026-10-12: D15 — it takes back two
     * refusals this door made: of a stop with no reason, and of one whose reason was not one line of plain text).
     * Stopping is the one thing open to anyone the house recognizes, and a door that sends a stop back to be worded
     * again is a door that did not stop. So the stop always lands, and it is what the HOUSE keeps that is bounded and
     * plain: at most {@see self::REASON_KEPT} characters of a line of plain text; the spelling, a line long, of
     * anything else ({@see Canonical::shown()}) — so that what the listing and the judge print of it is still read as
     * it is written; and nothing, when nothing was said.
     *
     * «CHARACTERS» ARE THE CODE POINTS OF THE TEXT, never its bytes: 256 letters of two or three bytes each are 256.
     * A cut may fall between a letter and a mark written over it; what is kept is still text.
     *
     * AND THE LINE SAYS WHICH REASON IT KEEPS A LENGTH OF. A stop keeps no signature — stopping asks for none — so
     * nothing a reader verifies depends on the reason: the digest of the line is of the line as it is written, and
     * that is what a reinstatement names. But whoever holds the reason as it was given can show that it is the one:
     * beside a reason that is not kept as it came, the line keeps how many characters it had and the SHA-256 of its
     * bytes as they came.
     *
     * @return array{string, ?string, array{characters: int, sha256: string}|null}
     */
    private static function reasonKept(mixed $given): array
    {
        if ($given === null || (\is_string($given) && trim($given) === '')) {
            return ['', 'no reason was given: the stop stands, and the listing says so', null];
        }
        $text = \is_string($given) ? trim($given) : null;
        $was = \is_string($given) ? ['characters' => mb_strlen($given), 'sha256' => 'sha256:' . hash('sha256', $given)] : null;
        if ($text === null || !Canonical::oneLine($text)) {
            return [Canonical::shown($given), 'the reason was not one line of plain text: the house keeps its spelling, a line long', $was];
        }
        if (mb_strlen($text) <= self::REASON_KEPT) {
            return [$text, null, null];
        }
        $cut = rtrim(mb_substr($text, 0, self::REASON_KEPT));

        return [Canonical::oneLine($cut) ? $cut : Canonical::shown($cut), \sprintf('the first %d of the %d characters of the reason are kept, and the line says which reason that was by its digest', mb_strlen($cut), mb_strlen($text)), $was];
    }

    /**
     * The tokens of a call as the house's terminal hands them to whoever signs it: for a stop, with a reason that is
     * not text SPELLED (the fifth review, 5-L1).
     *
     * D15: a stop is always heard and never refused for its reason. The terminal signs a call before it runs, and
     * what it signs is JSON: a reason carrying bytes that are not text was refused there — «Malformed UTF-8» —
     * before this door was asked, and the grant stayed in force. A stop cannot be made unsigned, so there was no way
     * around it. The reason is spelled here, the way this door spells one ({@see self::reasonKept()}): what is
     * signed is what is kept. Every other call, and a reason that is text, pass as they were typed.
     *
     * @param list<string> $tokens the tokens after the command
     *
     * @return list<string>
     */
    public static function atATerminal(string $operation, array $tokens): array
    {
        if (\Milpa\Console\McpProjector::toolName($operation) !== 'standing_suspend') {
            return $tokens;
        }

        return array_map(
            static fn (string $token): string => str_starts_with($token, '--reason=') && !mb_check_encoding($token, 'UTF-8')
                ? '--reason=' . Canonical::shown(substr($token, 9))
                : $token,
            $tokens,
        );
    }

    /**
     * What was typed after `standing:suspend`, with everything that is not the grant heard as the reason.
     *
     * The terminal refuses a flag it does not know, a flag with no value and a word with no place
     * ({@see \Milpa\AppRuntime\Console\RunnerInput::terminal()}), and for any other operation that is right. For a
     * stop it would be a refusal for its reason, which D15 took away: `--reason it went wrong`, with no quotes, has to
     * stop. So the grant is what `--grant` names, or else the first word that is not the reason's; `--sign` and `--json`
     * are the console's; and the rest, as typed, is the reason. Every other call passes as it was typed.
     *
     * @param list<string> $typed the words after the command
     *
     * @return list<string>
     */
    public static function stopAsTyped(string $operation, array $typed): array
    {
        if (\Milpa\Console\McpProjector::toolName($operation) !== 'standing_suspend') {
            return $typed;
        }
        $grant = $first = null;
        $console = $reason = [];
        foreach ($typed as $i => $word) {
            $after = $typed[$i - 1] ?? null;
            if (preg_match('/\A--(?:sign|json)(?:=|\z)/', $word) === 1) {
                $console[] = $word;
            } elseif (str_starts_with($word, '--grant=') || $after === '--grant') {
                $grant = $after === '--grant' ? $word : substr($word, 8);
            } elseif ($word !== '--grant' && $word !== '--reason') {
                $first ??= $after !== '--reason' && !str_starts_with($word, '-') ? $i : null;
                $reason[$i] = str_starts_with($word, '--reason=') ? substr($word, 9) : $word;
            }
        }
        if ($grant === null && $first !== null) {
            $grant = $reason[$first];
            unset($reason[$first]);
        }

        return [
            ...($grant === null ? [] : ['--grant=' . $grant]),
            ...($reason === [] ? [] : ['--reason=' . implode(' ', $reason)]),
            ...$console,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function granted(array $input): array
    {
        $root = $this->root();
        $book = $root === null ? null : StandingBook::forRoot($root, $this->verifier);
        if ($book === null || !$book->ledger()->exists()) {
            return ['ok' => true, 'grants' => [], 'note' => 'Nobody has given a standing grant in this house. A person gives one with standing:grant --sign.'];
        }
        $now = new \DateTimeImmutable();
        $only = \is_string($input['grant'] ?? null) ? trim($input['grant']) : null;
        $policy = $this->policy();
        $grants = [];
        foreach ($book->records() as $record) {
            if ($only !== null && $only !== '' && $record->grant->id !== $only) {
                continue;
            }
            // WHAT IS SHOWN IS WHAT THE JUDGE HONOURS (third review, L3). The book says where a grant stands; whether
            // the operations it was given over are still those is the judge's question — and a grant the book has in
            // force under which nothing runs was shown as «in force», with nothing to look at.
            $stands = $record->standsAs($now);
            $unhonoured = $stands === 'in force' && $policy !== null ? $policy->standing()->notHonoured($record, $policy->operationNamed(...), $policy->answeredTwice(...)) : [];
            $nothingRuns = $unhonoured !== [] && \count($unhonoured) === \count(array_unique(array_map(static fn (NamedCall $act): string => $act->operation->canonical, $record->grant->covers)));
            $grants[] = [
                'grant' => $record->grant->id,
                'stands_as' => $nothingRuns ? 'not honoured' : $stands,
                'because' => $record->why() ?? ($nothingRuns ? implode(' · ', array_values(array_unique($unhonoured))) : null),
                'not_honoured_for' => $unhonoured === [] || $nothingRuns ? null : $unhonoured,
                'suspension' => $record->suspension,
                'granted_by' => $record->grantedBy,
                'granted_at' => $record->grantedAt,
                'lends_to' => $record->grant->to,
                'covers' => array_map(static fn (NamedCall $act): string => self::spelled($act), $record->grant->covers),
                'ceiling' => $record->grant->toArray()['ceiling'],
                'conditions' => array_map(static fn (GrantCondition $condition): string => $condition->name . ' — ' . $condition->statement . ' — measured by ' . self::spelled($condition->by), $record->grant->conditions),
                'undo' => $record->grant->undo,
                'falsifier' => $record->grant->falsifier->name . ' — ' . $record->grant->falsifier->statement,
                'watched_by' => self::spelled($record->grant->falsifier->watcher) . ', every ' . $record->grant->falsifier->withinSeconds . ' s at most',
                'watcher_last_sign' => $record->watcherSignalAt?->format(\DATE_ATOM),
                'expires_at' => $record->grant->expiresAt?->format(\DATE_ATOM),
            ];
        }

        $recent = [];
        foreach ($book->ledger()->recent() as $entry) {
            if ($only !== null && $only !== '' && isset($entry['data']['grant']) && $entry['data']['grant'] !== $only) {
                continue;
            }
            $data = $entry['data'];
            $recent[] = trim(\sprintf(
                '%s  %s  %s',
                $entry['at'],
                $entry['type'],
                match ($entry['type']) {
                    // Every text of a line is said as it is spelled when it is not one line of plain text.
                    StandingLedger::MEASURED => \sprintf('%s on %s: %s', StandingBook::said($data['by'] ?? null), StandingBook::said($data['subject'] ?? null), ($data['ok'] ?? false) === true ? 'green' : 'red'),
                    StandingLedger::WATCHED => \sprintf('%s: %s', StandingBook::said($data['watcher'] ?? null), ($data['fired'] ?? null) === true ? 'FIRED' : 'quiet'),
                    StandingLedger::ABSORBED => \sprintf('«%s» %s on %s', StandingBook::said($data['grant'] ?? null), StandingBook::said($data['operation'] ?? null), StandingBook::said($data['subject'] ?? null)),
                    StandingLedger::REFUSED => \sprintf('«%s» %s: %s%s', StandingBook::said($data['grant'] ?? null), StandingBook::said($data['operation'] ?? null), StandingBook::said($data['reason'] ?? null), \is_string($data['then'] ?? null) ? ' — ' . StandingBook::said($data['then']) : ''),
                    StandingLedger::SUSPENDED => \sprintf('«%s» by %s: %s', StandingBook::said($data['grant'] ?? null), StandingBook::said($data['by'] ?? null), StandingBook::said($data['reason'] ?? null)),
                    default => '«' . StandingBook::said($data['grant'] ?? null) . '»',
                },
            ));
        }

        return [
            'ok' => true,
            'grants' => $grants,
            'recent' => $recent,
        ] + ($book->ledger()->fault() === null
            ? ($book->ledger()->nearlyFull() === null ? [] : ['book' => $book->ledger()->nearlyFull()])
            : ['book' => 'DOES NOT VERIFY: ' . $book->ledger()->fault() . '. No grant in it is honoured until a person has looked.']);
    }

    /**
     * The signature this call ran under, when it covers exactly this operation with exactly these arguments —
     * otherwise the sentence that says what is missing.
     *
     * @param array<string, mixed> $arguments
     */
    private function signature(string $operation, array $arguments): GrantedAuthorization|string
    {
        $granted = $this->container->has(GrantedAuthorization::class) ? $this->container->get(GrantedAuthorization::class) : null;
        if (!$granted instanceof GrantedAuthorization) {
            return "{$operation} requires the signature that names WHO decides; re-run with --sign";
        }
        $signed = $granted->authorization->arguments;
        ksort($signed, \SORT_STRING);
        ksort($arguments, \SORT_STRING);
        if ($granted->authorization->operation !== $operation || $signed !== $arguments) {
            return "the granted signature does not cover THIS {$operation}";
        }

        return $granted;
    }

    /** The house's own policy, when it is the boundary every operation runs through — the one that judges grants. */
    private function policy(): ?PluginAuthoringPolicy
    {
        $boundary = $this->container->has(OperationBoundary::class) ? $this->container->get(OperationBoundary::class) : null;

        return $boundary instanceof PluginAuthoringPolicy ? $boundary : null;
    }

    private function root(): ?string
    {
        if ($this->root !== null) {
            return rtrim($this->root, '/');
        }
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class) ? $this->container->get(\Milpa\Runtime\Kernel::class) : null;

        return $kernel instanceof \Milpa\Runtime\Kernel ? $kernel->root() : null;
    }

    /**
     * A named call as a person reads it before signing and in every listing: each fixed value AS IT IS SPELLED, AND
     * WHOLE. The word «true» and the answer true are two values a call is compared with: printed bare, the pair was
     * one.
     *
     * NEVER THROUGH {@see Canonical::shown()} ALONE (the contract's tenth review, L1; greenhouse decisions/0615). That
     * is how a REFUSAL says a value back, and it stops at a line: two values a grant can fix that differ after their
     * 95th byte were the same line here, and whoever drafted the grant chose what stood after it. A fixed value is
     * visible ASCII by the contract's own rule, so its JSON spelling is safe to print in full — and should a value
     * ever hold anything else, that spelling writes it as an escape.
     *
     * AND THE ARGUMENTS IT LEAVES FREE, BY NAME (fourth review, L3). A yes counts only from the run a condition
     * DESCRIBES, and what a run may carry is half of that description: an instrument that may be run with `lenient`
     * and one that may not were the same line here, to whoever had just signed and to whoever read the listing.
     */
    private static function spelled(NamedCall $call): string
    {
        $arguments = [];
        foreach ($call->arguments as $name => $value) {
            $arguments[] = $name . '=' . json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        }
        foreach ($call->free as $name) {
            $arguments[] = $name . ': any value';
        }

        return $call->operation->forCli() . ($arguments === [] ? '' : ' (' . implode(', ', $arguments) . ')');
    }

    /**
     * Why nothing is added to this book — or `null`: it verifies.
     *
     * A BOOK THAT DOES NOT VERIFY TAKES NO LINE, FROM ANYONE: not a grant, not a reinstatement, not a withdrawal, not
     * even a suspension. And it is said in those words, before any grant is looked up in it — a book broken at its
     * first line holds no grant at all, and «this house has no such grant» would name the wrong thing to fix.
     */
    private static function unverified(?StandingBook $book): ?string
    {
        $fault = $book?->ledger()->fault();

        return $fault === null ? null : 'the book of standing grants does not verify (' . $fault . '); a person looks at it before anything is added';
    }

    /** @return array{ok: false, error: string} */
    private static function no(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }
}
