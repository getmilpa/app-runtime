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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Characterizes the `recipe:apply` operation's DECLARATION — its effect ceiling, its intent
 * contract, its surfaces and its schema — the part of {@see RecipeOperations} that needs no booted
 * app. The handler itself is exercised from a running app (milpa/framework) and the cattle harness;
 * here the contract a reader of `coa list` depends on is pinned.
 *
 * @internal
 */
final class RecipeOperationsTest extends TestCase
{
    private function provider(): RecipeOperations
    {
        // operations() never touches the container — only the handler does — so a stub is enough.
        return new RecipeOperations($this->createStub(DIContainerInterface::class));
    }

    private function byName(string $name): Operation
    {
        $ops = $this->provider()->operations();
        // ALL THREE DOORS, NAMED — and still counted, so a fourth one cannot arrive unnoticed: this file
        // pins what a reader of `coa list` depends on.
        self::assertSame(['recipe:apply', 'recipe:plan', 'recipe:list', 'recipe:try'], array_map(static fn (Operation $o): string => $o->name, $ops));

        foreach ($ops as $op) {
            if ($op->name === $name) {
                return $op;
            }
        }

        self::fail("no operation named {$name}");
    }

    private function recipeApply(): Operation
    {
        return $this->byName('recipe:apply');
    }

    /**
     * 🚨 THE PLAN IS A READ, SO ASKING WHAT A RECIPE WOULD DO COSTS NO CEREMONY.
     *
     * This is the regression guard for what cost Rod two YubiKey touches: each signature bought a
     * PREREQUISITE — «unknown capability», then «no session store» — because the only way to ask
     * this sequence anything was to authorize it first. Rule S2 demands consent when subject is
     * Executable or above AND authority is Privileged or above; a read at None/Read cannot trip it,
     * for any arguments, which is why the contrast below is the whole fix (greenhouse decisions/0457).
     *
     * A descent was tried first and refused itself: `Descent` exists for «a rehearsal is not the
     * act», but `holds()` wants a SIGNED certificate bound to the handler digest for every axis under
     * `authority`, because a badly declared descent EXEMPTS instead of punishing. A read asks for no
     * exemption.
     */
    public function testThePlanIsAReadSoAskingWhatItWouldDoCostsNoCeremony(): void
    {
        $plan = $this->byName('recipe:plan');
        $ceiling = $plan->ceilingForCall(['recipe' => 'blog']);

        self::assertSame(Mutation::None, $ceiling->mutation);
        self::assertSame(Authority::Read, $ceiling->authority);
        self::assertSame(Subject::None, $ceiling->subject);
        self::assertFalse($plan->mutating);
        self::assertSame(['cli', 'tui', 'mcp'], $plan->surfaces);

        // AND THE CONTRAST, which is what a reader needs to see: the same recipe, the same app, one
        // door that must be authorized and one that answers.
        $apply = $this->recipeApply()->ceilingForCall(['recipe' => 'blog']);
        self::assertSame(Authority::Privileged, $apply->authority);
        self::assertSame(Subject::Executable, $apply->subject);

        if (class_exists(\Milpa\Console\Consent::class)) {
            self::assertFalse(
                \Milpa\Console\Consent::demanded($plan, ['recipe' => 'blog']),
                'a plan that demands consent is a plan nobody can read for free',
            );
            self::assertTrue(\Milpa\Console\Consent::demanded($this->recipeApply(), ['recipe' => 'blog']));
        }
    }

    /**
     * 🚨 A RECIPE'S SESSION NAMES ITSELF, so whoever resumes it asks here instead of guessing.
     *
     * The shape `recipe:<name>` was built as a string in one place and read nowhere, so `agent:answer`
     * — printing the hint after Rod answered a pause this operation had opened — told him to continue
     * with `agent "continue"`: a MODEL turn, spending provider requests on a sequence that resumes
     * with one signed call. A hint that names the wrong next step costs more than no hint, because it
     * is followed (greenhouse decisions/0457).
     */
    public function testARecipeSessionNamesItselfSoWhoeverResumesItDoesNotGuess(): void
    {
        self::assertSame('recipe:blog', RecipeOperations::sessionIdFor('blog'));
        self::assertSame('blog', RecipeOperations::recipeInSession('recipe:blog'));
        self::assertSame('blog', RecipeOperations::recipeInSession(RecipeOperations::sessionIdFor('blog')));

        // A session that belongs to no recipe says so, and the hint falls back to the agent's loop.
        self::assertNull(RecipeOperations::recipeInSession('agent:anything'));
        self::assertNull(RecipeOperations::recipeInSession('recipe:'));
    }

    /** The plan names the recipe it reads, like its sibling. */
    public function testThePlanRequiresARecipeName(): void
    {
        $schema = $this->byName('recipe:plan')->inputSchema;

        self::assertIsArray($schema);
        self::assertSame(['recipe'], $schema['required']);
        self::assertSame('string', $schema['properties']['recipe']['type']);
    }

    public function testItDeclaresTheCeilingOfWhatARecipeCanOriginate(): void
    {
        $ceiling = $this->recipeApply()->effectCeiling();

        self::assertSame(Mutation::Persistent, $ceiling->mutation);
        self::assertSame(Externality::ThirdParty, $ceiling->externality);
        self::assertSame(Reversibility::ManualRecovery, $ceiling->reversibility);
        self::assertSame(Authority::Privileged, $ceiling->authority);
        self::assertSame(Subject::Executable, $ceiling->subject);
    }

    public function testTheHumanMustNameTheRecipeAndItReachesEverySurfaceButHttp(): void
    {
        $op = $this->recipeApply();

        self::assertTrue($op->mutating);
        self::assertSame('recipe', $op->namedTarget);
        self::assertSame(['cli', 'tui', 'mcp'], $op->surfaces);
        self::assertNotContains('http', (array) $op->surfaces);
    }

    public function testItsSchemaRequiresARecipeName(): void
    {
        $schema = $this->recipeApply()->inputSchema;

        self::assertIsArray($schema);
        self::assertSame(['recipe'], $schema['required']);
        self::assertArrayHasKey('recipe', $schema['properties']);
        self::assertSame('string', $schema['properties']['recipe']['type']);
    }

    public function testRecipeListIsReadOnlyAndListsDeclaredRecipesDeterministically(): void
    {
        $list = $this->byName('recipe:list');
        $ceiling = $list->ceilingForCall([]);
        self::assertSame(Mutation::None, $ceiling->mutation);
        self::assertSame(Authority::Read, $ceiling->authority);
        self::assertSame(Subject::None, $ceiling->subject);
        self::assertFalse($list->mutating);
        self::assertSame(['cli', 'tui', 'mcp'], $list->surfaces);
        self::assertSame(['recipe:list'], $list->scopes);

        $root = sys_get_temp_dir() . '/milpa-recipe-list-' . bin2hex(random_bytes(5));
        mkdir($root . '/recipes', 0o775, true);

        try {
            file_put_contents($root . '/recipes/alpha.json', json_encode([
                'foundation' => [
                    'domain' => 'Alpha API',
                    'objective' => 'Manage items',
                ],
                'requires' => [
                    'capabilities' => ['milpa/nonexistent-test-cap'],
                ],
                'work' => [
                    ['op' => 'make', 'args' => ['what' => 'plugin', 'plugin' => 'Items', 'name' => 'Items']],
                ],
            ], \JSON_THROW_ON_ERROR));
            file_put_contents($root . '/recipes/broken.json', '{invalid-json');

            $container = new \Milpa\Container\DIContainer();
            $kernel = \Milpa\Runtime\Kernel::boot([
                'root' => $root,
                'plugins' => [],
                'config' => [],
                'container' => $container,
            ]);
            $container->registerService(\Milpa\Runtime\Kernel::class, $kernel);

            $ops = (new RecipeOperations($container))->operations();
            $handler = $ops[2]->handler;
            self::assertIsCallable($handler);
            $result = $handler([]);

            self::assertTrue($result['ok']);
            self::assertSame(2, $result['total']);
            self::assertSame('alpha', $result['recipes'][0]['name']);
            self::assertTrue($result['recipes'][0]['valid']);
            self::assertSame('Alpha API', $result['recipes'][0]['domain']);
            self::assertFalse($result['recipes'][0]['ready']);
            self::assertSame(['milpa/nonexistent-test-cap'], $result['recipes'][0]['missing']);
            self::assertSame(1, $result['recipes'][0]['workCount']);

            self::assertSame('broken', $result['recipes'][1]['name']);
            self::assertFalse($result['recipes'][1]['valid']);
            self::assertStringContainsString('not valid JSON', (string) $result['recipes'][1]['error']);
        } finally {
            @unlink($root . '/recipes/alpha.json');
            @unlink($root . '/recipes/broken.json');
            @rmdir($root . '/recipes');
            @rmdir($root);
        }
    }
}
