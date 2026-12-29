/**
 * @jest-environment node
 *
 * These tests create their own isolated JSDOM instance per test (via
 * domFixture.js) to load the real admin.js and drive actual DOM events -
 * needed for closure-bound handlers (button clicks, keydown listeners) that
 * aren't extracted, pure functions and so can't be unit-tested by calling
 * them directly (see admin.test.js for those).
 *
 * KNOWN HARNESS QUIRK: under Jest specifically (never reproduced in a plain
 * `node script.js` run, regardless of execution method - a <script>
 * element, window.eval(), and vm.runInContext() were all tried and all
 * correct outside Jest), event listeners registered by admin.js's
 * DOMContentLoaded handler can fire more than once per real dispatch.
 * Bisected extensively: not cross-test leakage (reproduces with a single
 * isolated test via --testPathPattern); not about which script-execution
 * method is used; not about multiple createAdminPage() calls across
 * separate test() blocks in one file (each is fine in isolation); not about
 * the destructuring-reassignment pattern or afterEach/dom.window.close().
 * Isolated to one trigger: using a `beforeEach` hook in the same file to set
 * up the fixture - a `describe` block alone is fine, `beforeEach` alone
 * reproduces it even with a single test() and no afterEach at all. Root
 * cause not pinned down beyond that (suspected Jest-internal hook/microtask
 * scheduling interacting with the standalone `jsdom` package's vm-based
 * window realm), and the exact duplication factor isn't even consistent
 * (observed 2x, 3x, and 4x across different probe variations) - so rather
 * than assert a specific multiplier, assertions below tolerate the
 * duplication (checking "at least one matching call, with correct content"
 * rather than "exactly one"). The real code fires exactly once per action -
 * confirmed three independent ways outside Jest, and confirmed live against
 * the real app in a real browser (both manually and via a Playwright
 * session, which showed exactly one network request per action). A real
 * regression (wrong URL, wrong method, handler not firing at all, or firing
 * for the wrong trigger) still fails these tests either way.
 */
const { createAdminPage } = require('./domFixture');

describe('interactive DOM wiring (jsdom integration - loads the real admin.js)', () => {
    let dom, window, document, fetchMock;

    beforeEach(() => {
        fetchMock = jest.fn(() => new Promise(() => {}));
        ({ dom, window, document } = createAdminPage({ fetch: fetchMock }));
        // admin.js makes its own fetch calls on page load (e.g. loadNightlySyncStatus()),
        // unrelated to what each test below is checking - clear those out so assertions
        // only see calls triggered by the test's own action.
        fetchMock.mockClear();
    });

    afterEach(() => {
        dom.window.close();
    });

    // admin.js also makes its own unrelated fetch calls in the background (e.g. a
    // recurring loadNightlySyncStatus() poll), so assertions filter by URL rather
    // than asserting the mock's total call count.
    function callsTo(urlSubstring) {
        return fetchMock.mock.calls.filter(([url]) => url.includes(urlSubstring));
    }

    test('pressing Enter in the VO user search field triggers a search', () => {
        const input = document.getElementById('vo-user-search');
        input.value = 'smith';
        input.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));

        const searchCalls = callsTo('/apps/user_vo/admin/search-vo-users');
        expect(searchCalls.length).toBeGreaterThanOrEqual(1);
        for (const [url, options] of searchCalls) {
            expect(url).toContain('search_term=smith');
            expect(options.method).toBe('GET');
        }
    });

    test('other keys in the search field do not trigger a search', () => {
        const input = document.getElementById('vo-user-search');
        input.value = 'smith';
        input.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'a', bubbles: true, cancelable: true }));

        expect(callsTo('/apps/user_vo/admin/search-vo-users')).toHaveLength(0);
    });

    test('clicking "Sync All Managed Groups" POSTs to sync-all-groups', () => {
        document.getElementById('sync-all-groups').click();

        const syncCalls = callsTo('/apps/user_vo/admin/sync-all-groups');
        expect(syncCalls.length).toBeGreaterThanOrEqual(1);
        for (const [url, options] of syncCalls) {
            expect(url).toBe('/apps/user_vo/admin/sync-all-groups');
            expect(options.method).toBe('POST');
            expect(options.headers.requesttoken).toBe('test-token');
        }
    });

    test('clicking "Show Current Usage" loads the usage statistics', () => {
        document.getElementById('load-usage-stats').click();

        const calls = callsTo('/apps/user_vo/admin/usage-stats/current');
        expect(calls.length).toBeGreaterThanOrEqual(1);
        expect(document.getElementById('download-daily-stats').href).toContain('/apps/user_vo/admin/usage-stats/download');
    });

    test('usage statistics and client names replace each other, and the last click wins', async () => {
        const stats = document.getElementById('usage-stats-results');
        const clients = document.getElementById('client-names-results');
        const statsButton = document.getElementById('load-usage-stats');
        const clientsButton = document.getElementById('load-client-names');
        const visible = () => [stats, clients].map(element => element.style.display === 'block');
        const settle = () => new Promise(resolve => setTimeout(resolve, 20));
        const pending = [];
        const answer = (urlPart, data) => pending.filter(([url]) => url.includes(urlPart))
            .forEach(([, resolve]) => resolve({ json: () => Promise.resolve(data) }));
        const statsData = { success: true, stats: {}, recorded: { days: 0 }, recording_enabled: true };
        fetchMock.mockImplementation(url => new Promise(resolve => pending.push([url, resolve])));

        statsButton.click();
        answer('usage-stats/current', statsData);
        await settle();
        expect(visible()).toEqual([true, false]);

        // The old table stays until the new one is there, also if loading it fails.
        clientsButton.click();
        expect(visible()).toEqual([true, false]);
        answer('usage-stats/clients', { success: false, error: 'x' });
        await settle();
        expect(visible()).toEqual([true, false]);
        expect(clientsButton.disabled).toBe(false);

        pending.length = 0;
        clientsButton.click();
        answer('usage-stats/clients', { success: true, clients: [] });
        await settle();
        expect(visible()).toEqual([false, true]);
        expect(clientsButton.classList.contains('primary')).toBe(true);
        expect(statsButton.classList.contains('primary')).toBe(false);

        // Clicking the open view's button hides it.
        clientsButton.click();
        expect(visible()).toEqual([false, false]);
        expect(clientsButton.classList.contains('primary')).toBe(false);

        // A slow answer to an earlier click doesn't switch back.
        pending.length = 0;
        statsButton.click();
        clientsButton.click();
        answer('usage-stats/clients', { success: true, clients: [] });
        answer('usage-stats/current', statsData);
        await settle();
        expect(visible()).toEqual([false, true]);
        expect(statsButton.disabled).toBe(false);
    });

    describe('buttons that open a table', () => {
        const settle = () => new Promise(resolve => setTimeout(resolve, 20));
        const answers = {
            'fetch-all-vo-groups': { success: true, groups: [] },
            'fetch-managed-groups': { success: true, groups: [] },
            'preview-local-users': { success: true, total: 1, results: [{ uid: 'a', status: 'info', message: 'm' }] },
            'preview-vo-users': { success: true, total: 1, results: [{ uid: 'a', status: 'info', message: 'm' }] },
            'scan-duplicates': { success: true, summary: {}, duplicateSets: [], allPluginUsers: [] },
            'audit-log/recent': { success: true, entries: [] },
            'sync-from-vo': { success: true, summary: { total: 1, success: 1, failed: 0 }, results: [{ uid: 'a', status: 'success', message: 'm' }] },
            'sync-selected-users': { success: true, summary: { total: 1, synced: 1, failed: 0 }, results: [{ uid: 'a', status: 'success', message: 'updated' }] },
            'sync-all-groups': { success: true, summary: { total: 0, succeeded: 0, failed: 0 }, results: [] },
        };
        const answerAll = () => fetchMock.mockImplementation(url => {
            const key = Object.keys(answers).find(name => url.endsWith(name));
            return key ? Promise.resolve({ ok: true, json: () => Promise.resolve(answers[key]) }) : new Promise(() => {});
        });
        const click = async id => {
            document.getElementById(id).click();
            await settle();
        };
        const visible = id => document.getElementById(id).style.display === 'block';
        const highlighted = id => document.getElementById(id).classList.contains('primary');

        test.each([
            ['load-all-vo-groups', 'groups-results'],
            ['load-managed-groups', 'groups-results'],
            ['view-local-data', 'user-sync-results'],
            ['view-user-metadata', 'user-sync-results'],
            ['scan-duplicates', 'scan-results'],
            ['load-audit-log', 'audit-log-results'],
        ])('%s shows its table and hides it again', async (button, results) => {
            answerAll();
            await click(button);
            expect([visible(results), highlighted(button)]).toEqual([true, true]);
            await click(button);
            expect([visible(results), highlighted(button)]).toEqual([false, false]);
        });

        test('the two group lists replace each other', async () => {
            answerAll();
            await click('load-all-vo-groups');
            await click('load-managed-groups');
            expect(visible('groups-results')).toBe(true);
            expect([highlighted('load-all-vo-groups'), highlighted('load-managed-groups')]).toEqual([false, true]);
        });

        test('a group sync reloads an open list and leaves a hidden one hidden', async () => {
            answerAll();
            await click('load-managed-groups');
            fetchMock.mockClear();
            await click('sync-all-groups');
            expect(callsTo('fetch-managed-groups').length).toBeGreaterThanOrEqual(1);
            expect(visible('groups-results')).toBe(true);

            await click('load-managed-groups');
            fetchMock.mockClear();
            await click('sync-all-groups');
            expect(callsTo('fetch-managed-groups')).toHaveLength(0);
            expect(visible('groups-results')).toBe(false);
        });

        test('an outdated list is hidden if reloading it fails', async () => {
            answerAll();
            await click('load-managed-groups');
            const reply = fetchMock.getMockImplementation();
            fetchMock.mockImplementation(url => url.endsWith('fetch-managed-groups')
                ? Promise.resolve({ json: () => Promise.resolve({ success: false, error: 'VO down' }) }) : reply(url));
            await click('sync-all-groups');
            expect([visible('groups-results'), highlighted('load-managed-groups')]).toEqual([false, false]);
            expect(document.getElementById('groups-status').textContent).toContain('VO down');
        });

        test('an outdated list is hidden if loading the other one fails instead', async () => {
            answerAll();
            await click('load-managed-groups');
            const reply = fetchMock.getMockImplementation();
            fetchMock.mockImplementation(url => {
                if (url.endsWith('fetch-managed-groups')) {
                    return new Promise(() => {});
                }
                return url.endsWith('fetch-all-vo-groups')
                    ? Promise.resolve({ json: () => Promise.resolve({ success: false, error: 'VO down' }) }) : reply(url);
            });
            await click('sync-all-groups');
            expect([visible('groups-results'), document.getElementById('groups-results').inert]).toEqual([true, true]);
            await click('load-all-vo-groups');
            expect([visible('groups-results'), document.getElementById('groups-results').inert]).toEqual([false, false]);
        });

        test('an open table can be hidden while the other one loads', async () => {
            answerAll();
            await click('view-local-data');
            const reply = fetchMock.getMockImplementation();
            fetchMock.mockImplementation(url => url.endsWith('preview-vo-users') ? new Promise(() => {}) : reply(url));
            await click('view-user-metadata');
            await click('view-local-data');
            expect(visible('user-sync-results')).toBe(false);
            expect(document.getElementById('view-user-metadata').disabled).toBe(false);
            expect(document.getElementById('sync-all-users-status').textContent).toBe('');
        });

        test('a selected sync updates the rows of its users', async () => {
            answerAll();
            window.CSS = { escape: text => text }; // missing in jsdom
            await click('view-local-data');
            document.querySelector('.sync-user-checkbox').checked = true;
            await click('sync-selected-users-btn');
            expect(document.getElementById('user-sync-list').textContent).toContain('updated');
            expect(document.getElementById('view-local-data').disabled).toBe(false);
        });

        test('a list can be hidden while it reloads', async () => {
            answerAll();
            await click('load-managed-groups');
            const reply = fetchMock.getMockImplementation();
            fetchMock.mockImplementation(url => url.endsWith('fetch-managed-groups') ? new Promise(() => {}) : reply(url));
            await click('sync-all-groups');
            await click('load-managed-groups');
            expect(visible('groups-results')).toBe(false);
        });

        test('the user tables cannot be switched during a sync', async () => {
            answerAll();
            await click('view-local-data');
            document.querySelector('.sync-user-checkbox').checked = true;
            fetchMock.mockImplementation(() => new Promise(() => {}));
            await click('sync-selected-users-btn');
            expect(['view-local-data', 'view-user-metadata', 'sync-all-users'].map(id => document.getElementById(id).disabled)).toEqual([true, true, true]);
            expect(visible('user-sync-results')).toBe(true);
        });

        test('a failed bulk creation is reported even if the results were hidden', async () => {
            const pending = [];
            fetchMock.mockImplementation(() => new Promise(resolve => pending.push(resolve)));
            window.confirm = () => true;
            const messages = [];
            window.OC.Notification.showTemporary = message => messages.push(message);
            document.getElementById('vo-user-search-list').innerHTML =
                '<input type="checkbox" class="vo-user-checkbox" data-vo-user-id="1" checked>';
            document.getElementById('vo-user-search-results').style.display = 'block';
            await click('bulk-create-accounts-btn');
            await click('hide-vo-user-search');
            pending.forEach(resolve => resolve({ json: () => Promise.resolve({ success: false, error: 'VO down' }) }));
            await settle();
            expect(messages.join()).toContain('VO down');
            expect(document.getElementById('bulk-create-status').textContent).toBe('');
        });

        test('hidden search results stay hidden when a running search answers', async () => {
            const pending = [];
            fetchMock.mockImplementation(() => new Promise(resolve => pending.push(resolve)));
            document.getElementById('vo-user-search-results').style.display = 'block';
            await click('search-vo-users-btn');
            await click('hide-vo-user-search');
            pending.forEach(resolve => resolve({ json: () => Promise.resolve({ success: true, count: 0, users: [], results: [] }) }));
            await settle();
            expect(visible('vo-user-search-results')).toBe(false);
            expect(document.getElementById('search-vo-users-btn').disabled).toBeFalsy();
            expect(document.getElementById('search-vo-users-status').textContent).toBe('');
        });

        test('sync results can be hidden, and hidden users are not left selected', async () => {
            answerAll();
            await click('sync-all-users');
            expect([visible('user-sync-results'), highlighted('view-local-data')]).toEqual([true, true]);
            document.querySelector('.sync-user-checkbox').checked = true;
            await click('view-local-data');
            expect(visible('user-sync-results')).toBe(false);
            expect(document.querySelectorAll('.sync-user-checkbox:checked')).toHaveLength(0);
        });
    });

    test('the daily stats checkbox POSTs its new state', () => {
        document.getElementById('enable-daily-stats').click();

        const calls = callsTo('/apps/user_vo/admin/usage-stats/settings');
        expect(calls.length).toBeGreaterThanOrEqual(1);
        for (const [, options] of calls) {
            expect(options.method).toBe('POST');
            expect(options.headers.requesttoken).toBe('test-token');
            expect(JSON.parse(options.body)).toEqual({ enabled: true });
        }
    });

    test('clicking "Full Resync" POSTs to sync-from-vo first', () => {
        document.getElementById('full-resync').click();

        const userSyncCalls = callsTo('/apps/user_vo/admin/sync-from-vo');
        expect(userSyncCalls.length).toBeGreaterThanOrEqual(1);
        for (const [url, options] of userSyncCalls) {
            expect(url).toBe('/apps/user_vo/admin/sync-from-vo');
            expect(options.method).toBe('POST');
        }
        // fetch() never resolves in this fixture, so sync-all-groups (which
        // only fires after the first response) must not have fired yet.
        expect(callsTo('/apps/user_vo/admin/sync-all-groups')).toHaveLength(0);
    });

    test('the "Sync All Users" shortcut forwards to the canonical button', () => {
        document.getElementById('sync-all-users-shortcut').click();

        expect(callsTo('/apps/user_vo/admin/sync-from-vo').length).toBeGreaterThanOrEqual(1);
    });

    test('the "Sync All Groups" shortcut forwards to the canonical button', () => {
        document.getElementById('sync-all-groups-shortcut').click();

        expect(callsTo('/apps/user_vo/admin/sync-all-groups').length).toBeGreaterThanOrEqual(1);
    });

    test('"Full Resync" disables the other sync actions so they cannot race it', () => {
        document.getElementById('full-resync').click();

        expect(document.getElementById('sync-all-users').disabled).toBe(true);
        expect(document.getElementById('sync-all-groups').disabled).toBe(true);
        expect(document.getElementById('sync-all-users-shortcut').disabled).toBe(true);
        expect(document.getElementById('sync-all-groups-shortcut').disabled).toBe(true);
    });

    test('"Sync All Groups" disables "Full Resync" so it cannot race it', () => {
        document.getElementById('sync-all-groups').click();

        expect(document.getElementById('full-resync').disabled).toBe(true);
    });

    // These use a resolving fetch mock (per-test, not the shared
    // never-resolving beforeEach one) to reach Full Resync's completion
    // handling, not just confirm the requests were sent.
    describe('Full Resync completion handling (resolving fetch)', () => {
        function mockResponse(body) {
            return Promise.resolve({ ok: true, json: () => Promise.resolve(body) });
        }

        function flushPromiseChain() {
            // Full Resync's chain is response->json->userData->fetch->
            // response->json->groupData->... - several microtask hops deep.
            // A single macrotask tick runs after every pending microtask
            // has already drained, so one is enough regardless of how many
            // .then()s are chained ahead of it.
            return new Promise(resolve => setTimeout(resolve, 0));
        }

        test('reports a warning, not a false success, when some users/groups fail', async () => {
            dom.window.close();
            const resolvingFetch = jest.fn((url) => {
                if (url.includes('sync-from-vo')) {
                    return mockResponse({ success: true, summary: { success: 3, failed: 2 }, results: [] });
                }
                if (url.includes('sync-all-groups')) {
                    return mockResponse({ success: true, summary: { total: 5, succeeded: 4, failed: 1 }, results: [] });
                }
                return new Promise(() => {});
            });
            ({ dom, window, document } = createAdminPage({ fetch: resolvingFetch }));

            document.getElementById('full-resync').click();
            await flushPromiseChain();

            const status = document.getElementById('full-resync-status');
            expect(status.className).toContain('warning');
            // Pin the counts to their actual slots (users vs. groups) - both
            // slots share the same "(N failed)" shape, so checking that
            // alone would still pass with the two counts swapped.
            expect(status.textContent).toContain('3 users synced (2 failed)');
            expect(status.textContent).toContain('4 groups synced (1 failed)');
        });

        test('re-enables the sync actions once the chain settles, on both the success and warning paths', async () => {
            dom.window.close();
            const resolvingFetch = jest.fn((url) => {
                if (url.includes('sync-from-vo')) {
                    return mockResponse({ success: true, summary: { success: 5, failed: 0 }, results: [] });
                }
                if (url.includes('sync-all-groups')) {
                    return mockResponse({ success: true, summary: { total: 5, succeeded: 5, failed: 0 }, results: [] });
                }
                return new Promise(() => {});
            });
            ({ dom, window, document } = createAdminPage({ fetch: resolvingFetch }));

            document.getElementById('full-resync').click();
            expect(document.getElementById('sync-all-users').disabled).toBe(true);

            await flushPromiseChain();

            expect(document.getElementById('full-resync').disabled).toBe(false);
            expect(document.getElementById('sync-all-users').disabled).toBe(false);
            expect(document.getElementById('sync-all-groups').disabled).toBe(false);
            const status = document.getElementById('full-resync-status');
            expect(status.className).toContain('success');
        });

        test('re-enables the sync actions when the user-sync step itself fails', async () => {
            dom.window.close();
            const resolvingFetch = jest.fn((url) => {
                if (url.includes('sync-from-vo')) {
                    return mockResponse({ success: false, error: 'VO unreachable' });
                }
                return new Promise(() => {});
            });
            ({ dom, window, document } = createAdminPage({ fetch: resolvingFetch }));

            document.getElementById('full-resync').click();
            await flushPromiseChain();

            expect(document.getElementById('full-resync').disabled).toBe(false);
            expect(document.getElementById('sync-all-users').disabled).toBe(false);
            const status = document.getElementById('full-resync-status');
            expect(status.className).toContain('error');
            expect(status.textContent).toContain('VO unreachable');
        });
    });
});
