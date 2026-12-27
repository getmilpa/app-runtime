/**
 * Approves ONE operation with a passkey. It reads the operation from the query (?operation=&arguments=&session=), asks
 * the server for a challenge bound to that call, runs the ceremony, and posts the assertion back. The base64url helpers
 * are the standard WebAuthn marshalling.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency · Apache-2.0
 */
(function () {
  'use strict';

  const q = new URLSearchParams(location.search);
  const operation = q.get('operation') || '';
  const session = q.get('session') || null;
  let args = {};
  try { args = JSON.parse(q.get('arguments') || '{}'); } catch (e) { args = {}; }
  document.getElementById('op').textContent = operation + ' ' + JSON.stringify(args);

  const b64uToBuf = s => Uint8Array.from(atob(s.replace(/-/g,'+').replace(/_/g,'/')), c => c.charCodeAt(0));
  const bufToB64u = b => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');

  async function approve() {
    const btn = document.getElementById('go'); const out = document.getElementById('out');
    btn.disabled = true; out.textContent = '';
    try {
      // Same lesson as the sign-in page (greenhouse evidence/0519): an extension that replaced
      // navigator.credentials.get can swallow the ceremony without a dialog or an error.
      if (!/\[native code\]/.test(String(navigator.credentials.get))) {
        out.className = 'r no';
        out.textContent = 'A browser extension has replaced navigator.credentials.get on this page. If no passkey dialog opens, retry in a browser profile without that extension.';
      }
      const opt = await (await fetch('/webauthn/intent/options', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({ operation, arguments: args, session })
      })).json();

      // Non-discoverable credentials (residentKey: discouraged at enrollment) are only found when the
      // request names them — that is what allowCredentials is for. User verification is required, as
      // at enrollment: the human's touch/PIN, not mere presence.
      const allow = (opt.allowCredentials || []).map(c => ({ type: c.type, id: b64uToBuf(c.id) }));
      const assertion = await navigator.credentials.get({ publicKey: {
        challenge: b64uToBuf(opt.challenge),
        rpId: opt.rpId,
        allowCredentials: allow,
        userVerification: 'required',
        timeout: 60000,
      }});

      const r = assertion.response;
      const res = await (await fetch('/webauthn/intent/admit', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({
          credentialId: bufToB64u(assertion.rawId),
          clientDataJSON: bufToB64u(r.clientDataJSON),
          authenticatorData: bufToB64u(r.authenticatorData),
          signature: bufToB64u(r.signature),
        })
      })).json();

      out.className = 'r ' + (res.authorized ? 'ok' : 'no');
      out.textContent = res.authorized ? ('Authorized: ' + res.operation) : ('Refused: ' + (res.error || 'unknown'));
    } catch (e) {
      out.className = 'r no'; out.textContent = 'Ceremony failed: ' + e.message;
    } finally { btn.disabled = false; }
  }
  document.getElementById('go').addEventListener('click', approve);
})();
