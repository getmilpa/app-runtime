<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\AuthoringInputWitness;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\AppRuntime\Agent\TrialInputWitness;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * El vigía del bucle estéril (Q-P19-R).
 *
 * Lo que se prueba aquí es la distinción que decide todo: repetir algo que FALLÓ no es lo mismo que
 * repetir algo que funcionó, ni que insistir cambiando los argumentos. Un detector que no separe esas
 * tres cosas estorba trabajo legítimo — y ése es el falsificador 2 del pre-registro.
 */
final class SterileLoopGuardTest extends TestCase
{
    private function falla(string $error = 'para «plugin» los dos argumentos nombran el mismo artefacto'): string
    {
        return json_encode(['ok' => false, 'error' => $error], \JSON_UNESCAPED_UNICODE) ?: '';
    }

    /** Con la tolerancia en dos, la tercera idéntica no se ejecuta — y el motivo dice qué falló. */
    public function testTheThirdIdenticalFailingCallIsStopped(): void
    {
        $vigia = new SterileLoopGuard();
        $args = ['what' => 'plugin', 'plugin' => 'Hola', 'name' => 'HolaPlugin'];

        self::assertNull($vigia->motivoParaNoRepetir('make', $args), 'la primera no se toca');
        $vigia->anota('make', $args, $this->falla(), true);

        self::assertNull($vigia->motivoParaNoRepetir('make', $args), 'la segunda tampoco: insistir una vez es legítimo');
        $vigia->anota('make', $args, $this->falla(), true);

        $motivo = $vigia->motivoParaNoRepetir('make', $args);
        self::assertNotNull($motivo, 'la tercera sí');
        self::assertStringContainsString('make', $motivo);
        self::assertStringContainsString('dos veces', $motivo);
        self::assertStringContainsString('nombran el mismo artefacto', $motivo, 'con el error que la herramienta ya dijo');
    }

    /**
     * REPETIR ALGO QUE FUNCIONÓ NO ES UN BUCLE ESTÉRIL.
     *
     * Listar dos veces, releer un archivo, verificar después de escribir: son trabajo, no
     * repetición. Un vigía que los cortara volvería inútil la observación.
     */
    public function testRepeatingSomethingThatWorkedIsNeverStopped(): void
    {
        $vigia = new SterileLoopGuard();
        $ok = json_encode(['ok' => true, 'plugins' => []]) ?: '';

        for ($i = 0; $i < 5; ++$i) {
            $vigia->anota('plugins_list', [], $ok, true);
            self::assertNull($vigia->motivoParaNoRepetir('plugins_list', []));
        }
    }

    /** Cambiar los argumentos ES corregir: la cuenta arranca de cero para la llamada nueva. */
    public function testChangingTheArgumentsStartsOver(): void
    {
        $vigia = new SterileLoopGuard();
        $malos = ['what' => 'plugin', 'plugin' => 'Hola', 'name' => 'HolaPlugin'];
        $vigia->anota('make', $malos, $this->falla(), true);
        $vigia->anota('make', $malos, $this->falla(), true);

        $buenos = ['what' => 'plugin', 'plugin' => 'HolaPlugin', 'name' => 'HolaPlugin'];
        self::assertNull($vigia->motivoParaNoRepetir('make', $buenos), 'corregir no se castiga');
        self::assertNotNull($vigia->motivoParaNoRepetir('make', $malos), 'y la vieja sigue vetada');
    }

    /** El orden de las llaves no hace distinta a una llamada: se compara el contenido, no el JSON. */
    public function testTheKeyOrderDoesNotDisguiseARepetition(): void
    {
        $vigia = new SterileLoopGuard();
        $vigia->anota('make', ['a' => 1, 'b' => 2], $this->falla(), true);
        $vigia->anota('make', ['b' => 2, 'a' => 1], $this->falla(), true);

        self::assertNotNull($vigia->motivoParaNoRepetir('make', ['a' => 1, 'b' => 2]));
    }

    /**
     * UN ÉXITO BORRA LA CUENTA: lo que falló dos veces y luego funcionó no está en bucle.
     *
     * Sin esto, un fallo transitorio —una base ocupada, un archivo en uso— dejaría la llamada vetada
     * para siempre en la sesión, que es peor que el problema que se vino a resolver.
     */
    public function testASuccessForgetsThePastFailures(): void
    {
        $vigia = new SterileLoopGuard();
        $args = ['x' => 1];
        $vigia->anota('make', $args, $this->falla(), true);
        $vigia->anota('make', $args, $this->falla(), true);
        $vigia->anota('make', $args, json_encode(['ok' => true]) ?: '', true);

        self::assertNull($vigia->motivoParaNoRepetir('make', $args));
    }

    /**
     * EL FALLO DE LA HERRAMIENTA TAMBIÉN CUENTA, no sólo el que la operación declara.
     *
     * Son dos niveles distintos: `ok:false` en el payload es la operación diciendo que no pudo, y
     * `$ok === false` es el runtime diciendo que la herramienta ni corrió. Las dos son fallos y las
     * dos se repiten igual.
     */
    public function testARuntimeFailureCountsToo(): void
    {
        $vigia = new SterileLoopGuard();
        $vigia->anota('make', ['x' => 1], 'Validation error: missing what', false);
        $vigia->anota('make', ['x' => 1], 'Validation error: missing what', false);

        $motivo = $vigia->motivoParaNoRepetir('make', ['x' => 1]);
        self::assertNotNull($motivo);
        self::assertStringContainsString('Validation error', $motivo);
    }

    /** Un resultado que no es JSON no se adivina: sin `ok` declarado y con el runtime en verde, pasó. */
    public function testAResultThatIsNotJsonIsNotGuessedToBeAFailure(): void
    {
        $vigia = new SterileLoopGuard();
        $vigia->anota('grep', ['q' => 'x'], 'no matches found', true);
        $vigia->anota('grep', ['q' => 'x'], 'no matches found', true);

        self::assertNull($vigia->motivoParaNoRepetir('grep', ['q' => 'x']), 'no se parsea prosa para inventar un fallo');
    }

    /** La tolerancia es de quien construye el vigía: cero significa cortar a la segunda. */
    public function testTheToleranceIsConfigurable(): void
    {
        $vigia = new SterileLoopGuard(tolerancia: 1);
        $vigia->anota('make', ['x' => 1], $this->falla(), true);

        self::assertNotNull($vigia->motivoParaNoRepetir('make', ['x' => 1]));
    }

    public function testMutatingWorkspaceSuccessInvalidatesStaleOtherFileFailuresWhilePreservingTrueLoops(): void
    {
        $guard = new SterileLoopGuard();
        $pluginArgs = ['plugin' => 'Blog', 'class' => 'Blog', 'content' => '<?php class Blog {}'];
        $guard->anota('implement', $pluginArgs, $this->falla('missing method on PostService'), true);
        $guard->anota('implement', $pluginArgs, $this->falla('missing method on PostService'), true);
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $pluginArgs), 'control: repeated identical failures stay blocked');

        // Negative controls: read-only calls, failed writes, dry runs, staging drafts, and confirmation prompts do NOT clear it.
        $guard->anota('source_read', ['target' => 'PostService'], '{"ok":true}', true);
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], $this->falla('edit failed'), true);
        $guard->anota('make', ['what' => 'service', 'plugin' => 'Blog', 'name' => 'Helper', 'dry_run' => true], '{"ok":true}', true);
        $guard->anota('implement', ['plugin' => 'Blog', 'class' => 'PostService', 'mode' => 'start', 'content' => '<?php'], '{"ok":true}', true);
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], '{"requires_confirmation":true,"confirm_token":"t"}', true);
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $pluginArgs));

        // Positive: succeeding edit on a collaborator class clears the stale failure so retrying implement Blog is allowed.
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'edits' => [['find' => 'a', 'replace' => 'b']]], '{"ok":true}', true);
        self::assertNull($guard->motivoParaNoRepetir('implement', $pluginArgs));
    }

    public function testCollaboratorEditInvalidatesWitnessedImplementFinishInSameWorkspaceButNotAnotherWorkspace(): void
    {
        $root = sys_get_temp_dir() . '/sterile-cross-file-' . bin2hex(random_bytes(6));
        mkdir($root . '/src/Plugins/Blog', 0o700, true);
        $part = 'src/Plugins/Blog/Blog.php.milpa-part';
        file_put_contents($root . '/' . $part, '<?php // unchanged draft');
        try {
            $ws1 = 'w1111222233334444';
            $ws2 = 'w5555666677778888';
            $finishArgs = ['plugin' => 'Blog', 'class' => 'Blog', 'mode' => 'finish', 'workspace' => $ws1];
            $attempt = new TrialInputAttempt('att-1', $root, $root . '/copy', 'implement', $finishArgs);
            $witness = AuthoringInputWitness::fromObservation($attempt, [
                'id' => $attempt->id,
                'copy' => $attempt->copy,
                'operation' => 'implement',
                'arguments' => $finishArgs,
                'scope' => TrialInputWitness::SCOPE,
                'complete_execution_inputs' => false,
                'status' => 'known',
                'inputs' => [$part => ['facets' => ['presence'], 'before' => ['kind' => 'file']]],
            ]);
            self::assertSame('known', $witness->status);

            $guard = new SterileLoopGuard();
            $guard->anota('implement', $finishArgs, $this->falla('collaborator broken'), false, $witness);
            $guard->anota('implement', $finishArgs, $this->falla('collaborator broken'), false, $witness);
            self::assertNotNull($guard->motivoParaNoRepetir('implement', $finishArgs));

            // Negative controls: editing in a DIFFERENT concrete trial workspace, in the house, or in a standalone trial does NOT unblock ws1.
            $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'workspace' => $ws2], '{"ok":true}', true);
            $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], '{"ok":true}', true);
            $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'workspace' => 'new'], '{"ok":true}', true);
            $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], '{"ok":true,"ran_in_trial":true,"applied":false,"workspace":"w9999888877776666"}', true);
            self::assertNotNull($guard->motivoParaNoRepetir('implement', $finishArgs));

            // Positive: editing a collaborator in the SAME workspace unblocks retrying implement finish.
            $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'workspace' => $ws1], '{"ok":true}', true);
            self::assertNull($guard->motivoParaNoRepetir('implement', $finishArgs));
        } finally {
            @unlink($root . '/' . $part);
            @rmdir($root . '/src/Plugins/Blog');
            @rmdir($root . '/src/Plugins');
            @rmdir($root . '/src');
            @rmdir($root);
        }
    }

    public function testWorkspaceInvalidationIsStrictlyIsolatedBetweenHouseTrialsAndStandaloneTrials(): void
    {
        $ws1 = 'w1111222233334444';
        $ws2 = 'w5555666677778888';
        $wsNew = 'w9999888877776666';
        $houseArgs = ['plugin' => 'Blog', 'class' => 'Blog', 'content' => '<?php class Blog {}'];
        $ws1Args = $houseArgs + ['workspace' => $ws1];
        $ws2Args = $houseArgs + ['workspace' => $ws2];

        $guard = new SterileLoopGuard();
        foreach ([$houseArgs, $ws1Args, $ws2Args] as $args) {
            $guard->anota('implement', $args, $this->falla('missing method'), true);
            $guard->anota('implement', $args, $this->falla('missing method'), true);
            self::assertNotNull($guard->motivoParaNoRepetir('implement', $args));
        }

        // Unpromoted standalone trial edits (workspace=new or omitted workspace returning ran_in_trial: true, applied: false)
        // must clear NEITHER house NOR any concrete open trial.
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'workspace' => 'new'], '{"ok":true}', true);
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'workspace' => 'new'], (string) json_encode([
            'ok' => true, 'ran_in_trial' => true, 'applied' => false, 'workspace' => $wsNew,
        ]), true);
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], (string) json_encode([
            'ok' => true, 'ran_in_trial' => true, 'applied' => false, 'workspace' => $wsNew,
        ]), true);
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], (string) json_encode([
            'ok' => true, 'ran_in_trial' => true, 'applied' => false,
        ]), true);
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $houseArgs), 'standalone trial must never clear house');
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $ws1Args), 'standalone trial must never clear w1');
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $ws2Args), 'standalone trial must never clear w2');

        // Editing in w1 clears w1 ONLY — NOT w2 and NOT house.
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService', 'workspace' => $ws1], '{"ok":true}', true);
        self::assertNull($guard->motivoParaNoRepetir('implement', $ws1Args));
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $ws2Args), 'editing w1 must not clear w2');
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $houseArgs), 'editing w1 must not clear house');

        // Editing in house clears house ONLY — NOT w2.
        $guard->anota('edit', ['plugin' => 'Blog', 'class' => 'PostService'], '{"ok":true}', true);
        self::assertNull($guard->motivoParaNoRepetir('implement', $houseArgs));
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $ws2Args), 'editing house must not clear w2');
    }

    public function testSterileLoopRefusalReturnsToModelWithoutAbortingLegAndClearsAfterCollaboratorEdit(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build Blog and PostService', AutonomyMode::Auto);
        $session = $store->load('s');
        self::assertNotNull($session);

        $writeEffect = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Executable, rollbackContract: 'undo');
        $implementOp = new Operation('implement', 'Implement class', static fn (): array => ['ok' => true], mutating: true, effects: $writeEffect);
        $editOp = new Operation('edit', 'Edit class', static fn (): array => ['ok' => true], mutating: true, effects: $writeEffect);

        $collaboratorFixed = false;
        $registry = new ToolRegistry(new NullLogger());
        $registry->register('implement', 'Implement class', ['type' => 'object'], static function () use (&$collaboratorFixed): array {
            return $collaboratorFixed ? ['ok' => true] : ['ok' => false, 'error' => 'PostService::listPublished missing'];
        }, new ToolOptions(mutating: true, scopes: ['work:write']));
        $registry->register('edit', 'Edit class', ['type' => 'object'], static function () use (&$collaboratorFixed): array {
            $collaboratorFixed = true;

            return ['ok' => true];
        }, new ToolOptions(mutating: true, scopes: ['work:write']));

        $gate = new SessionToolGate($store, $session, [$implementOp, $editOp], vigiaDeBucle: new SterileLoopGuard());
        $bridge = new ConsentBridge($registry, gate: $gate, recorder: $gate, authority: new ToolContext(principal: 'fixture', scopes: ['work:write']));

        // Drive an AgentOrchestrator leg: fail implement twice -> 3rd call hits SterileLoopGuard (non-terminating!)
        // -> model edits collaborator PostService -> retries identical implement Blog and succeeds!
        $blogArgs = ['plugin' => 'Blog', 'class' => 'Blog', 'content' => '<?php class Blog {}'];
        $script = [
            ['implement', $blogArgs],
            ['implement', $blogArgs],
            ['implement', $blogArgs],
            ['edit', ['plugin' => 'Blog', 'class' => 'PostService']],
            ['implement', $blogArgs],
        ];
        $heard = [];
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::exactly(6))->method('generateResponse')->willReturnCallback(
            static function (string $prompt, array $tools, array $messages) use (&$script, &$heard): array {
                $heard[] = $messages[array_key_last($messages)]['content'];
                $next = array_shift($script);

                return $next === null
                    ? ['role' => 'assistant', 'content' => 'Blog implemented after fixing PostService.']
                    : ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                        'id' => uniqid('call'),
                        'type' => 'function',
                        'function' => ['name' => $next[0], 'arguments' => (string) json_encode($next[1])],
                    ]]];
            },
        );

        $loop = new AgentOrchestrator($llm, $bridge, maxSteps: 8);
        $answer = $loop->run('Build Blog.');

        self::assertSame(RunEnd::FinalAnswer, $loop->termination()?->reason);
        self::assertStringContainsString('Blog implemented', $answer);
        self::assertStringContainsString('ya falló dos veces', $heard[3], 'sterile-loop refusal returns to the model instead of ending the leg');
        self::assertStringContainsString('"ok":true', $heard[5], 'retrying implement Blog after editing PostService runs and succeeds');

        // Negative control: on the SAME gate instance, triggering a sterile-loop refusal sets loopRefusedTool,
        // and the very next non-loop refusal (consent pause on the same tool) MUST clear it and keep optionRemoved === false.
        $store->setMode('s', AutonomyMode::Ask);
        $askSession = $store->load('s');
        self::assertNotNull($askSession);
        $askGuard = new SterileLoopGuard();
        $askGuard->anota('implement', $blogArgs, $this->falla('broken'), true);
        $askGuard->anota('implement', $blogArgs, $this->falla('broken'), true);
        $askGate = new SessionToolGate($store, $askSession, [$implementOp], vigiaDeBucle: $askGuard);
        $askBridge = new ConsentBridge($registry, gate: $askGate, recorder: $askGate, authority: new ToolContext(principal: 'fixture', scopes: ['work:write']));
        try {
            $askBridge->callTool('implement', $blogArgs);
            self::fail('Expected sterile-loop refusal first.');
        } catch (ToolCallRefused $loopRefused) {
            self::assertTrue($loopRefused->optionRemoved);
            self::assertTrue($askGate->refusalWasSterileLoop('implement'));
        }
        try {
            $askBridge->callTool('implement', ['plugin' => 'Blog', 'class' => 'Other', 'content' => '<?php class Other {}']);
            self::fail('Expected consent refusal in Ask mode on the same gate.');
        } catch (ToolCallRefused $refused) {
            self::assertFalse($refused->optionRemoved);
            self::assertFalse($askGate->refusalWasSterileLoop('implement'));
        }
    }
}
