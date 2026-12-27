/**
 * The board page's own script: it reads the fold, answers the open question and follows the live stream.
 * `board-painter.js` runs before it and paints the activity line.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency · Apache-2.0
 */
(function () {
    'use strict';

    // What the server chose for this page, as data ({@see BoardPage::render()}): never interpolated into code.
    const config = JSON.parse(document.getElementById('milpa-board-config').textContent);
    const boardUrl = config.board;
    const subscribeUrl = config.subscribe;
    const answerUrl = config.answer;
    const session = config.session;
    const board = document.getElementById('milpa-board');
    const status = document.getElementById('milpa-board-status');
    const answerBar = document.getElementById('milpa-answer');
    const tokenField = document.getElementById('milpa-answer-token');
    const yesButton = document.getElementById('milpa-answer-yes');
    const noButton = document.getElementById('milpa-answer-no');
    const answerStatus = document.getElementById('milpa-answer-status');

    // READING NEEDS THE ACTOR TOO (greenhouse decisions/0082): the fold is a session's private facts, so
    // the data fetch carries the same header the answer does. Without a token there is nothing to send —
    // the server answers 401 and the page says what it needs instead of painting an empty board.
    function authHeaders() {
        const token = tokenField.value.trim();
        return token === '' ? {} : { 'Authorization': 'Bearer ' + token };
    }

    function repaint() {
        // The server renders the board with the ONE Live component now; the page sets the returned
        // HTML as-is instead of re-deriving the markup here (greenhouse evidence/0296).
        return fetch(boardUrl, { headers: authHeaders() })
            .then(function (r) {
                if (r.status === 401 || r.status === 403) {
                    status.textContent = tokenField.value.trim() === ''
                        ? 'pega un token con agent:read o agent:answer para ver el board'
                        : 'este token no puede leer el board (' + r.status + ')';
                    return null;
                }
                return r.text();
            })
            .then(function (html) {
                if (html === null) { return; }
                board.innerHTML = html;
                // The bar follows the FOLD, not this page's memory of what it sent: the rendered
                // board carries the waiting alert exactly when a question is open, so its presence
                // is the fold's own answer — closed the moment the stream says so, even when someone
                // else answered from the terminal.
                // A promotion is answered where its code is read (greenhouse decisions/0628): this board shows none.
                answerBar.hidden = board.querySelector('.milpa-board-waiting') === null
                    || board.querySelector('.milpa-board-waiting--promotion') !== null;
            })
            .catch(function () { status.textContent = 'the board endpoint is unreachable'; });
    }

    // The token lives in this field and in the request header — NEVER in the URL, which ends up in
    // history and logs, and NEVER in browser storage, which outlives the consent it was pasted for.
    function armButtons() {
        const armed = tokenField.value.trim() !== '';
        yesButton.disabled = !armed;
        noButton.disabled = !armed;
    }
    tokenField.addEventListener('input', armButtons);
    tokenField.addEventListener('change', repaint);

    function shownQuestion() {
        const alert = board.querySelector('.milpa-board-waiting');
        return alert === null ? '' : (alert.getAttribute('data-question') || '');
    }

    function answer(value) {
        yesButton.disabled = true;
        noButton.disabled = true;
        answerStatus.textContent = 'answering…';
        fetch(answerUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Authorization': 'Bearer ' + tokenField.value.trim(),
            },
            // THE QUESTION THE PAGE SHOWED, named (greenhouse decisions/0633): if another one is waiting by now, the house
            // refuses instead of answering it.
            body: JSON.stringify({ session: session, answer: value, question: shownQuestion() }),
        })
            .then(function (r) {
                return r.json().catch(function () { return null; }).then(function (data) {
                    return { status: r.status, data: data };
                });
            })
            .then(function (r) {
                if (r.status < 300 && r.data && r.data.ok !== false) {
                    answerStatus.textContent = 'answered: ' + value;
                } else {
                    // The server's refusal, VERBATIM. Rephrasing «no verified actor» into something
                    // friendlier would hide exactly the fact the human needs in order to fix it.
                    answerStatus.textContent = r.data && typeof r.data.error === 'string'
                        ? r.data.error
                        : 'refused (HTTP ' + r.status + ')';
                }
                armButtons();
                scheduleRepaint();
            })
            .catch(function () {
                answerStatus.textContent = 'the answer endpoint is unreachable';
                armButtons();
            });
    }
    yesButton.addEventListener('click', function () { answer('yes'); });
    noButton.addEventListener('click', function () { answer('no'); });

    // Every pushed fact schedules a refetch of the fold. On purpose there is NO list here of which
    // kinds change the board: such a list would be a second copy of what the projector already
    // decides, and it would diverge on the event nobody tested. Coalescing keeps it cheap.
    let pending = null;
    function scheduleRepaint() {
        if (pending !== null) { return; }
        pending = setTimeout(function () { pending = null; repaint(); }, 300);
    }

    repaint();

    if (subscribeUrl === null) {
        // No hub, no pretending: the board is a photograph until the app wires one.
        status.textContent = 'no live push wired — this view repaints only on reload';
        return;
    }

    // The board is transport-agnostic on the SERVER (greenhouse evidence/0291); the browser must still
    // speak the transport's own subscribe protocol. SSE (http hub) and WebSocket (ws) are two client
    // shapes for one stream, chosen here by the URL scheme the config declared. Both feed one handler.
    function onFact(dataString) {
        let event = null;
        try { event = JSON.parse(dataString); } catch (e) { return; }
        const line = MilpaBoard.paintActivity(event);
        if (line !== null) {
            // textContent, never innerHTML: the activity line carries model-written text.
            status.textContent = line;
        }
        scheduleRepaint();
    }

    if (subscribeUrl.slice(0, 3) === 'ws:' || subscribeUrl.slice(0, 4) === 'wss:') {
        const socket = new WebSocket(subscribeUrl);
        // Whatever happened while disconnected is already in the fold — refetching IS catching up.
        socket.onopen = function () { status.textContent = 'live'; scheduleRepaint(); };
        socket.onclose = function () { status.textContent = 'reconnecting — the board may be behind'; };
        socket.onmessage = function (message) { onFact(message.data); };
    } else {
        const source = new EventSource(subscribeUrl);
        source.onopen = function () { status.textContent = 'live'; scheduleRepaint(); };
        // EventSource reconnects by itself; the surface's duty is to stop wearing a live face.
        source.onerror = function () { status.textContent = 'reconnecting — the board may be behind'; };
        source.onmessage = function (message) { onFact(message.data); };
    }
})();
