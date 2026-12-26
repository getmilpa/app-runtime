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

namespace Milpa\AppRuntime\Tests\Config;

use Milpa\AppRuntime\Config\SecretArguments;
use Milpa\AppRuntime\Config\SecretRedaction;
use Milpa\AppRuntime\Operations\PresentationOverrideOperations;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Command\CommandProvider;
use Milpa\EventStore\Event;
use PHPUnit\Framework\TestCase;

/**
 * Which arguments of a call are a credential, before the house keeps it anywhere.
 *
 * @guards the one operation of this package that is handed a credential, by either of its names
 *
 * @refuses to read a credential out of any other call
 *
 * @subject-in milpa/app-runtime
 */
final class SecretArgumentsTest extends TestCase
{
    private const CALL = ['key' => 'partner.secret', 'value' => 'whsec_9a8b7c6d'];

    public function testTheCredentialOfADeclarationIsReadByEitherOfItsNames(): void
    {
        foreach (['provider:declare', 'provider_declare'] as $name) {
            self::assertSame(['whsec_9a8b7c6d'], SecretArguments::of($name, self::CALL), $name);
            self::assertSame(['key' => 'partner.secret', 'value' => SecretRedaction::REDACTED], SecretArguments::masked($name, self::CALL), $name);
        }
    }

    public function testWhateverStandsInItsPlaceIsMasked(): void
    {
        self::assertSame(['value' => SecretRedaction::REDACTED], SecretArguments::masked('provider_declare', ['value' => ['nested' => 'abc']]));
        self::assertSame(['48213377'], SecretArguments::of('provider_declare', ['value' => 48213377]));
        self::assertSame(['abc', '1234'], SecretArguments::of('provider_declare', ['value' => ['nested' => 'abc', [null, 1234]]]));
        self::assertSame([], SecretArguments::of('provider_declare', ['key' => ['nested' => 'abc'], 'file' => '/outside']));
        self::assertSame(['key' => 'partner.secret', 'forget' => true], SecretArguments::masked('provider_declare', ['key' => 'partner.secret', 'forget' => true]), 'an argument that was not given is not invented');
    }

    /** THE CONTROL: a value is a credential because of who is handed it, and `config:set` is not. */
    public function testAnotherOperationWithTheSameArgumentsHasNone(): void
    {
        self::assertSame([], SecretArguments::of('config:set', self::CALL));
        self::assertSame(self::CALL, SecretArguments::masked('config_set', self::CALL));
    }

    public function testWhatASessionProposedIsReadFromItsQuestions(): void
    {
        $asked = static fn (mixed $why): Event => new Event('agent-session:s', 'session.question_asked', ['id' => 'q', 'why' => $why], 1);
        $why = static fn (string $operation): string => (string) json_encode(['operation' => $operation, 'arguments' => self::CALL]);

        self::assertSame(['whsec_9a8b7c6d'], SecretArguments::proposedIn([
            // Only a question is one: another event may carry a `why` of its own.
            new Event('agent-session:s', 'session.turn', ['why' => str_replace('whsec_9a8b7c6d', 'another-value', $why('provider:declare'))], 1),
            $asked(null),
            $asked('needs a person'),
            $asked('{"operation":"provider:declare"}'),
            $asked($why('config:set')),
            $asked($why('provider:declare')),
        ]));
    }

    /**
     * An operation says its input is a credential where PHP asks it to: `#[\SensitiveParameter]` on its handler. One
     * of this package that says so and is missing from the list fails here, and so does a name nobody declares.
     */
    public function testTheListIsTheOperationsWhoseHandlerIsHandedACredential(): void
    {
        $house = new AgentHouse(plugins: []);
        $sensitive = [];
        $read = 0;
        try {
            foreach (glob(\dirname(__DIR__, 2) . '/src/Operations/*Operations.php') ?: [] as $file) {
                $class = 'Milpa\\AppRuntime\\Operations\\' . basename($file, '.php');
                if (!is_a($class, CommandProvider::class, true)) {
                    continue;
                }
                // The one built from its own store instead of a container is only asked what it declares.
                $provider = $class === PresentationOverrideOperations::class
                    ? (new \ReflectionClass($class))->newInstanceWithoutConstructor()
                    : Operations::provider($class, $house->container);
                foreach ($provider->operations() as $operation) {
                    ++$read;
                    if (\is_callable($operation->handler) && self::isHandedACredential(\Closure::fromCallable($operation->handler))) {
                        $sensitive[$operation->name] = array_keys($operation->inputSchema['properties'] ?? []);
                    }
                }
            }
        } finally {
            $house->demolish();
        }

        self::assertGreaterThan(30, $read, 'the premise: the operations of the package were read');
        self::assertSame(array_keys(SecretArguments::TAKEN), array_keys($sensitive));
        foreach (SecretArguments::TAKEN as $operation => $arguments) {
            self::assertSame([], array_diff($arguments, $sensitive[$operation]), "{$operation} declares every argument the list names");
        }
    }

    private static function isHandedACredential(\Closure $handler): bool
    {
        $input = (new \ReflectionFunction($handler))->getParameters()[0] ?? null;

        return $input !== null && $input->getAttributes(\SensitiveParameter::class) !== [];
    }
}
