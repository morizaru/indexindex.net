'use strict';
const autoPanel = document.querySelector('[data-kadocomi-auto]');
if (autoPanel) {
    const start = autoPanel.querySelector('[data-auto-start]');
    const stop = autoPanel.querySelector('[data-auto-stop]');
    const status = autoPanel.querySelector('[data-auto-status]');
    const current = autoPanel.querySelector('[data-auto-current]');
    const remaining = autoPanel.querySelector('[data-auto-remaining]');
    const log = autoPanel.querySelector('[data-auto-log]');
    let running = false, stopping = false, inFlight = false, timer = null, run = '', ids = [], due = 0;
    let availableCount = Number(autoPanel.dataset.autoTarget) || 0;
    let counts = {target: availableCount, processed: 0, registered: 0, review: 0, skipped: 0, errors: 0};
    const renderCounts = () => autoPanel.querySelectorAll('[data-auto-count]').forEach(el => {
        el.textContent = String(counts[el.dataset.autoCount] || 0);
    });
    const request = async action => {
        const response = await fetch(autoPanel.dataset.endpoint, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: {'Accept': 'application/json'},
            body: new URLSearchParams({action, csrf_token: autoPanel.dataset.csrf, run})
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error('処理状態を確認できませんでした。ページを再読み込みしてください。');
        return data;
    };
    const finish = message => {
        running = false; clearTimeout(timer); timer = null;
        start.disabled = availableCount === 0; stop.disabled = true; status.textContent = message;
        remaining.textContent = '0'; current.textContent = '—';
    };
    const stopRun = async () => {
        inFlight = true;
        try { await request('stop'); finish('停止しました。'); }
        catch (error) { finish(error.message); }
        finally { inFlight = false; }
    };
    const tick = () => {
        if (!running) return;
        if (stopping) { if (!inFlight) void stopRun(); return; }
        const seconds = Math.max(0, Math.ceil((due - performance.now()) / 1000));
        remaining.textContent = String(seconds);
        if (seconds > 0) { status.textContent = '次の取得を待っています。'; timer = setTimeout(tick, 200); }
        else void processOne();
    };
    const processOne = async () => {
        if (!running || stopping || inFlight) return;
        if (!ids.length) { finish('完了しました。対象候補はありません。'); return; }
        inFlight = true; current.textContent = ids[0]; status.textContent = '実行中';
        try {
            const data = await request('process');
            if (data.status === 'done') { availableCount = 0; finish('完了しました。'); return; }
            if (!['rate_limited', 'busy'].includes(data.status)) {
                if (!['registered', 'review_required', 'skipped', 'error'].includes(data.status)) throw new Error('応答を確認できませんでした。再読み込みしてください。');
                ids.shift(); availableCount = ids.length; counts.processed++;
                const key = {registered: 'registered', review_required: 'review', skipped: 'skipped', error: 'errors'}[data.status];
                counts[key]++;
                if (data.status === 'error') counts.review++;
                renderCounts();
                const item = document.createElement('li');
                item.textContent = `${data.external_work_id}：${data.message}`; log.appendChild(item);
                document.querySelectorAll('[data-candidate-id]').forEach(row => {
                    if (row.dataset.candidateId !== data.external_work_id) return;
                    if (data.status === 'registered') row.hidden = true;
                    else row.querySelector('[data-candidate-status]').textContent = data.message;
                });
            }
            // Server returns time remaining at response creation, measured from fetch START.
            due = performance.now() + Math.max(0, Number(data.remaining_seconds) || 0) * 1000;
        } catch (error) { finish(error.message); }
        finally { inFlight = false; }
        if (running) {
            if (stopping) await stopRun();
            else if (!ids.length) finish('完了しました。');
            else tick();
        }
    };
    renderCounts();
    start.disabled = availableCount === 0;
    start.addEventListener('click', async () => {
        if (running || inFlight || availableCount === 0) return;
        running = true; stopping = false; inFlight = true; start.disabled = true; stop.disabled = false;
        status.textContent = '開始しています。'; log.replaceChildren();
        counts = {target: availableCount, processed: 0, registered: 0, review: 0, skipped: 0, errors: 0}; renderCounts();
        try {
            const data = await request('start'); run = data.run; ids = data.ids;
            availableCount = ids.length; counts.target = availableCount; renderCounts(); due = 0;
        } catch (error) { finish(error.message); }
        finally { inFlight = false; }
        if (running) tick();
    });
    stop.addEventListener('click', () => {
        stopping = true; stop.disabled = true; clearTimeout(timer);
        status.textContent = inFlight ? '現在の1件が完了したら停止します。' : '停止しています。';
        if (!inFlight) void stopRun();
    });
}

const addAuthorButton = document.querySelector('[data-add-author]');
const authorRows = document.querySelector('[data-author-rows]');
const authorTemplate = document.querySelector('#author-row-template');
if (addAuthorButton && authorRows && authorTemplate) {
    addAuthorButton.hidden = false;
    addAuthorButton.disabled = Number(authorRows.dataset.nextIndex) >= 50;
    addAuthorButton.addEventListener('click', () => {
        const index = Number(authorRows.dataset.nextIndex);
        if (!Number.isSafeInteger(index) || index >= 50) return;
        const fragment = authorTemplate.content.cloneNode(true);
        fragment.querySelectorAll('[name], [id], [for]').forEach(element => {
            ['name', 'id', 'for'].forEach(attribute => {
                if (element.hasAttribute(attribute)) {
                    element.setAttribute(attribute, element.getAttribute(attribute).replaceAll('__INDEX__', String(index)));
                }
            });
        });
        const heading = fragment.querySelector('h3');
        if (heading) heading.textContent = `作者 ${index + 1}`;
        const order = fragment.querySelector('[data-author-order]');
        if (order) order.value = String(index + 1);
        authorRows.appendChild(fragment);
        authorRows.dataset.nextIndex = String(index + 1);
        authorRows.lastElementChild.querySelector('input').focus();
        addAuthorButton.disabled = index + 1 >= 50;
    });
}

const addEpisodeButton = document.querySelector('[data-add-episode]');
const episodeRows = document.querySelector('[data-episode-rows]');
const episodeTemplate = document.querySelector('#episode-row-template');
if (addEpisodeButton && episodeRows && episodeTemplate) {
    addEpisodeButton.hidden = false;
    addEpisodeButton.addEventListener('click', () => {
        const index = Number(episodeRows.dataset.nextIndex);
        if (!Number.isSafeInteger(index) || index < 0) return;
        const fragment = episodeTemplate.content.cloneNode(true);
        fragment.querySelectorAll('[name], [id], [for]').forEach(element => {
            ['name', 'id', 'for'].forEach(attribute => {
                if (element.hasAttribute(attribute)) {
                    element.setAttribute(attribute, element.getAttribute(attribute).replaceAll('__INDEX__', String(index)));
                }
            });
        });
        fragment.querySelector('h3').textContent = `エピソード ${index + 1}`;
        episodeRows.appendChild(fragment);
        episodeRows.dataset.nextIndex = String(index + 1);
        episodeRows.lastElementChild.querySelector('input:not([type="hidden"])').focus();
    });
    episodeRows.addEventListener('change', event => {
        if (event.target.matches('[data-episode-latest]') && event.target.checked) {
            episodeRows.querySelectorAll('[data-episode-latest]').forEach(input => {
                if (input !== event.target) input.checked = false;
            });
        }
    });
}


document.querySelectorAll('[data-confirm-creator-delete]').forEach(form => {
    form.addEventListener('submit', event => {
        if (!window.confirm('この人物を削除します。よろしいですか？')) {
            event.preventDefault();
        }
    });
});
