<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Web\Controllers;

use Milpa\AppRuntime\Agent\PasskeyIntentAdmission;
use Milpa\AppRuntime\Web\RegisteredCredentialIds;
use Milpa\AppRuntime\Web\Live\GateCeremonyAssets;
use Milpa\Auth\WebAuthn\RelyingParty;
use Milpa\Auth\WebAuthn\UserVerificationRequirement;
use Milpa\Command\Consent\OperationId;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The browser ceremony for a PROOF-BACKED INTENT (greenhouse decisions/0187, evidence/0459/0464).
 *
 * Where {@see PasskeyController} turns a passkey into a login session, this turns one into AUTHORITY
 * for a concrete operation. It is the WEB channel's equivalent of the CLI's gpg signature ceremony
 * (greenhouse decisions/0056): the ceremony PRODUCES a proof-backed authorisation for an exact call —
 * the human, shown the operation, approves it with their passkey — and the run consumes it. The two
 * doors:
 *
 *   POST /webauthn/intent/options  {operation, arguments, session}  → a challenge bound to THAT call
 *   POST /webauthn/intent/admit    {the assertion}                  → the call is authorised, or not
 *
 * `admit` re-verifies the assertion live through {@see PasskeyIntentAdmission} — a registered
 * credential, a live signature, the challenge spent once — and mints a `ConsentGrant` for the bound
 * call. The grade is produced by that verification, never read from storage (evidence/0254): an
 * unregistered credential, a bad signature, or a replayed or unbound challenge authorise nothing.
 *
 * The options carry `allowCredentials` with every registered id, as the login options do (greenhouse
 * decisions/0206): a non-discoverable key answers only a request that names it.
 */
final class PasskeyIntentController
{
    public function __construct(
        private readonly PasskeyIntentAdmission $admission,
        private readonly RegisteredCredentialIds $registered,
        private readonly RelyingParty $relyingParty,
    ) {
    }

    /**
     * Issue a challenge bound to a concrete call, naming every registered credential. The client shows
     * the operation and runs the ceremony.
     */
    public function intentOptions(ServerRequestInterface $request): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        if (!\is_array($body) || !\is_string($body['operation'] ?? null) || ($body['operation'] === '')) {
            return $this->json(400, ['error' => 'passkey_bad_request', 'message' => '`operation` is required.']);
        }

        $arguments = \is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $session = \is_string($body['session'] ?? null) ? $body['session'] : null;

        $challenge = $this->admission->challengeFor(new OperationId($body['operation']), $arguments, $session);

        return $this->json(200, [
            'rpId' => $this->relyingParty->id,
            'challenge' => self::base64UrlEncode($challenge),
            'allowCredentials' => $this->registered->allowCredentials(),
            'userVerification' => UserVerificationRequirement::Required->value,
            'operation' => $body['operation'],
            'arguments' => $arguments,
        ]);
    }

    /** Turn an assertion into a proof-backed authorisation for the call its challenge was bound to. */
    public function intentAdmit(ServerRequestInterface $request): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        if (!\is_array($body)) {
            return $this->json(400, ['error' => 'passkey_bad_request', 'message' => 'The body is not a JSON object.']);
        }

        $credentialId = \is_string($body['credentialId'] ?? null) ? $body['credentialId'] : '';
        $clientData = self::base64UrlDecode(\is_string($body['clientDataJSON'] ?? null) ? $body['clientDataJSON'] : '');
        $authData = self::base64UrlDecode(\is_string($body['authenticatorData'] ?? null) ? $body['authenticatorData'] : '');
        $signature = self::base64UrlDecode(\is_string($body['signature'] ?? null) ? $body['signature'] : '');
        if ($credentialId === '' || $clientData === null || $authData === null || $signature === null) {
            return $this->json(400, ['error' => 'passkey_bad_request', 'message' => 'credentialId, clientDataJSON, authenticatorData and signature are required.']);
        }

        $grant = $this->admission->admit($this->relyingParty, $credentialId, $clientData, $authData, $signature);
        if ($grant === null) {
            // One message, so the door does not tell an attacker which check failed.
            return $this->json(401, ['ok' => false, 'error' => 'passkey_rejected']);
        }

        return $this->json(200, [
            'ok' => true,
            'authorized' => true,
            'operation' => $grant->operation->canonical,
            'principal' => $grant->principal,
            'evidence' => $grant->evidence(),
        ]);
    }

    /** The ceremony page: shows the operation and runs `navigator.credentials.get`. */
    public function page(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(
            200,
            ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
            $this->html(),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(int $status, array $body): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
            (string) json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        );
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    private function html(): string
    {
        // The page is the same for every operation: its script reads which one from the query
        // (?operation=&session=) and asks the server for a challenge bound to it.
        $styles = GateCeremonyAssets::url(GateCeremonyAssets::INTENT_STYLESHEET);
        $script = GateCeremonyAssets::url(GateCeremonyAssets::INTENT_MODULE);

        return <<<HTML
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Approve operation</title>
<link rel="stylesheet" href="{$styles}">
<h1>Approve this operation</h1>
<p>Your passkey confirms this exact action. Nothing else is authorized by it.</p>
<div class="op" id="op">…</div>
<p><button id="go">Approve with passkey</button></p>
<div id="out"></div>
<script src="{$script}" defer></script>
HTML;
    }
}
