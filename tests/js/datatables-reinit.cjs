#!/usr/bin/env node
// Browser test for the DataTables loading code in public/js/main.js.php.
//
// It runs the real main.js.php (rendered by render-main-js.php) with the
// real jQuery and both DataTables builds the layouts load: 1.13.4 (home.phtml)
// and 1.10.7 (admin.phtml, layout.phtml). Each grid is a server-side grid
// whose answers this script sends, after a delay the page chooses.
//
// Checks, on both builds:
//  1. A grid that has loaded can be destroyed and built again on the same
//     <table>, with destroy() and with bDestroy. Loading state kept in the
//     table's .data() made 1.13 overflow the stack here, because 1.13 merges
//     the table's .data() into its init options and deep-copies them.
//  2. A rebuilt grid shows the grey waiting line (wrapper class dt-waiting)
//     on its first load, also when the rebuild aborts a request in flight.
//     These checks empty the <tbody> first: the waiting line is only for a
//     table with no rows to show. One that still shows rows gets the bar.
//  3. That rebuild aborts the old request, so its late answer never draws
//     the old grid's rows into the new one.
//  4. A grid that has loaded and is empty gets no waiting line when it
//     redraws: that line is for the first load only.
//  5. Every load stays shown once the loading delay has passed: no
//     skeleton rows and no loading bar arrive late.
//  6. When two draws overlap on a live grid, a late failure of the older
//     one never shows the failure row over the newer draw. An HTTP error
//     leaves the newer rows in place. JSON that is not a usable answer
//     (null) is DataTables' own business once it is stale: 1.13 draws an
//     empty table and 1.10 throws reading json.error. Only the failure row
//     is checked for it, and that one 1.10 error is allowed.
//  7. A failure of the current draw does show the failure row: HTTP 403
//     says the user has no access, and a null answer offers to try again.
//  8. A slow load does show its indicator once the loading delay passes:
//     five skeleton rows when the table has no rows, and the bar over the
//     rows it already shows.
//  9. After a rebuild, a late "processing done" from the old instance does
//     not end the new instance's loading state.
// 10. A grid destroyed after an unusable answer arrives, but before its
//     failure row is drawn, keeps whatever the page put in the table.
// 11. A grid destroyed within the loading delay cancels its skeleton timer,
//     so the timer cannot hide what the page put in the table. This uses a
//     legacy fnServerData grid with only a success handler, as some admin
//     pages do: its aborted request never ends DataTables' processing.
// Each build asks for its own generation of rows (gridGen), and each check
// with rows waits for that generation, so a build that never happened cannot
// pass. The empty-grid check counts draws instead, as empty rows carry no
// generation.
//
// Run:  node tests/js/datatables-reinit.cjs
// Needs PHP (PHP_BINARY, or the usual install paths), puppeteer-core (NODE_PATH or a local node_modules) and Chrome
// (CHROME_PATH, or the usual install paths on macOS and Linux).

'use strict';

const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

let puppeteer;
try {
    puppeteer = require('puppeteer-core');
} catch (_) {
    console.error('puppeteer-core not found. Install it outside the repo and set NODE_PATH to its node_modules.');
    process.exit(2);
}

const ROOT = path.resolve(__dirname, '..', '..');
const PUBLIC = path.join(ROOT, 'public');
const ORIGIN = 'http://ept.test';

const BUILDS = {
    '1.13.4': 'assets/home/datatables/jquery.dataTables.min.js',
    '1.10.7': 'assets/plugins/datatables/jquery.dataTables.js',
};

function findChrome() {
    const candidates = [
        process.env.CHROME_PATH,
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
    ].filter(Boolean);
    const found = candidates.find((p) => fs.existsSync(p));
    if (!found) {
        console.error('Chrome not found. Set CHROME_PATH.');
        process.exit(2);
    }
    return found;
}

// An absolute path, not a name looked up through PATH.
function findPhp() {
    const candidates = [
        process.env.PHP_BINARY,
        '/opt/homebrew/bin/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
    ].filter(Boolean);
    const found = candidates.find((p) => path.isAbsolute(p) && fs.existsSync(p));
    if (!found) {
        console.error('PHP not found. Set PHP_BINARY to its absolute path.');
        process.exit(2);
    }
    return found;
}

const mainJs = execFileSync(findPhp(), [path.join(__dirname, 'render-main-js.php')], { encoding: 'utf8' });

function pageHtml(build) {
    return `<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
<table id="grid"><thead><tr><th>Lab</th><th>Country</th></tr></thead><tbody></tbody></table>
<script src="/js/jquery-3.7.1.min.js"></script>
<script src="/${BUILDS[build]}"></script>
<script src="/main.js"></script>
<script>
    window.gridDelay = 0;
    window.gridGen = 1;
    window.gridEmpty = false;
    window.gridFail = '';
    window.destroyOnNull = false;
    window.aborted = 0;
    window.draws = 0;
    window.waitingSeen = false;
    window.errors = [];
    window.allowNullThrow = false;
    // A listener, not window.onerror: jQuery's trigger() also calls
    // window.onerror for DataTables' own 'error' event.
    window.addEventListener('error', function (e) {
        if (window.allowNullThrow && String(e.message).indexOf("reading 'error'") !== -1 &&
            String(e.filename || '').indexOf('/assets/plugins/datatables/jquery.dataTables.js') !== -1) {
            return;
        }
        window.errors.push(String(e.message));
    });
    $(document).on('draw.dt', function () { window.draws++; });
    $(document).ajaxComplete(function (e, xhr) {
        if (xhr.statusText === 'abort') {
            window.aborted++;
        }
    });
    // Records whether the wrapper got the grey waiting line during a load.
    $(document).on('processing.dt', function (e, settings, loading) {
        if (loading && $(settings.nTableWrapper).hasClass('dt-waiting')) {
            window.waitingSeen = true;
        }
    });
    window.buildLegacyGrid = function () {
        $('#grid').DataTable({
            bServerSide: true,
            sAjaxSource: '/grid',
            fnServerData: function (source, aoData, fnCallback) {
                aoData.push({ name: 'delay', value: window.gridDelay }, { name: 'gen', value: window.gridGen });
                $.ajax({ url: source, data: aoData, dataType: 'json', success: fnCallback });
            }
        });
    };
    window.buildGrid = function () {
        try {
            $('#grid').DataTable({
                bDestroy: true,
                serverSide: true,
                ajax: {
                    url: '/grid',
                    data: function (d) { d.delay = window.gridDelay; d.gen = window.gridGen; d.empty = window.gridEmpty ? 1 : 0; d.fail = window.gridFail; },
                    // Destroys the grid after the answer is handled and before
                    // main.js.php's deferred failure check runs (a timer).
                    dataFilter: function (data) {
                        if (window.destroyOnNull && data === 'null') {
                            window.destroyOnNull = false;
                            queueMicrotask(function () {
                                $('#grid').DataTable().destroy();
                                $('#grid tbody').html('<tr><td>Replacement</td><td>row</td></tr>');
                            });
                        }
                        return data;
                    }
                }
            });
        } catch (err) {
            window.errors.push(String(err && err.message || err));
        }
    };
</script>
</body></html>`;
}

async function serve(page, build) {
    await page.setRequestInterception(true);
    page.on('request', (req) => {
        const url = new URL(req.url());
        if (url.origin !== ORIGIN) {
            req.abort();
            return;
        }
        if (url.pathname === '/') {
            req.respond({ contentType: 'text/html', body: pageHtml(build) });
            return;
        }
        if (url.pathname === '/main.js') {
            req.respond({ contentType: 'application/javascript', body: mainJs });
            return;
        }
        if (url.pathname === '/grid') {
            const echo = url.searchParams.get('sEcho');
            const draw = Number(url.searchParams.get('draw') || echo) || 1;
            const delay = Number(url.searchParams.get('delay')) || 0;
            const gen = Number(url.searchParams.get('gen')) || 1;
            const empty = url.searchParams.get('empty') === '1';
            const fail = url.searchParams.get('fail') || '';
            const rows = empty ? [] : [['Lab g' + gen + '-' + draw, 'Country A'], ['Lab g' + gen + '-' + draw + 'b', 'Country B']];
            const body = JSON.stringify(echo !== null ? {
                sEcho: echo,
                iTotalRecords: rows.length,
                iTotalDisplayRecords: rows.length,
                aaData: rows,
            } : {
                draw,
                recordsTotal: rows.length,
                recordsFiltered: rows.length,
                data: rows,
            });
            let answer = { contentType: 'application/json', body };
            if (fail === '403') {
                answer = { status: 403, contentType: 'application/json', body: '{}' };
            } else if (fail === 'null') {
                answer = { contentType: 'application/json', body: 'null' };
            }
            setTimeout(() => {
                req.respond(answer).catch(() => {});
            }, delay);
            return;
        }
        const file = path.join(PUBLIC, url.pathname);
        if (!file.startsWith(PUBLIC + path.sep) || !fs.existsSync(file)) {
            req.respond({ status: 404, body: '' });
            return;
        }
        req.respond({ contentType: 'application/javascript', body: fs.readFileSync(file) });
    });
}

// The loading delay in main.js.php (DT_LOADING_DELAY) plus a margin.
const SETTLE_MS = 350;

// Waits until the grid is no longer busy and shows rows of generation gen,
// then checks that the rows are still shown once the loading delay is over.
async function loaded(page, gen) {
    const prefix = 'Lab g' + gen + '-';
    await page.waitForFunction((p) => {
        const $t = $('#grid');
        return $t.attr('aria-busy') === 'false' && $t.find('tbody td').first().text().indexOf(p) === 0;
    }, { timeout: 5000 }, prefix);
    await wait(SETTLE_MS);
    const late = await page.evaluate((p) => {
        const $t = $('#grid');
        const $first = $t.find('tbody tr').first();
        if ($t.find('tbody tr.dt-skel').length) {
            return 'skeleton rows appeared after the load';
        }
        if ($t.closest('.dataTables_wrapper').is('.dt-loading, .dt-waiting')) {
            return 'loading class left on the wrapper after the load';
        }
        if (!$first.is(':visible') || $first.find('td').first().text().indexOf(p) !== 0) {
            return 'loaded rows hidden after the load';
        }
        return '';
    }, prefix);
    if (late) {
        throw new Error(late);
    }
}

// Waits until the grid is no longer busy and shows its empty row.
async function loadedEmpty(page) {
    await page.waitForFunction(() => {
        const $t = $('#grid');
        return $t.attr('aria-busy') === 'false' && $t.find('tbody td.dataTables_empty').length === 1;
    }, { timeout: 5000 });
}

function wait(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

async function runBuild(browser, build) {
    const page = await browser.newPage();
    const failures = [];
    let allowNullThrow = false;
    page.on('pageerror', (err) => {
        const top = String(err.stack || '').split('\n')[1] || '';
        const inDataTables = top.includes('/assets/plugins/datatables/jquery.dataTables.js:');
        if (allowNullThrow && /reading 'error'/.test(err.message) && inDataTables) {
            return;
        }
        failures.push('page error: ' + err.message);
    });
    await serve(page, build);
    await page.goto(ORIGIN + '/');

    const check = async (name, fn) => {
        try {
            await fn();
            const errors = await page.evaluate(() => window.errors.splice(0));
            if (errors.length) {
                throw new Error(errors.join('; '));
            }
            console.log(`  ok   ${build}  ${name}`);
        } catch (err) {
            failures.push(`${name}: ${err.message}`);
            console.log(`  FAIL ${build}  ${name}: ${err.message}`);
        }
    };

    // Every page.evaluate below returns nothing: a DataTables API object
    // returned to Puppeteer overflows the stack while it is serialised.
    const version = await page.evaluate(() => $.fn.dataTable.version);
    if (version !== build) {
        failures.push(`version: loaded DataTables ${version}, expected ${build}`);
    }

    await check('first load', async () => {
        await page.evaluate(() => { window.gridGen = 1; window.buildGrid(); });
        await loaded(page, 1);
    });

    await check('destroy() then init again on the same table', async () => {
        await page.evaluate(() => {
            window.gridGen = 2;
            $('#grid').DataTable().destroy();
            window.buildGrid();
        });
        await loaded(page, 2);
    });

    await check('rebuild with bDestroy on the same table', async () => {
        await page.evaluate(() => { window.gridGen = 3; window.buildGrid(); });
        await loaded(page, 3);
    });

    await check('rebuilt grid shows the waiting line on its first load', async () => {
        await page.evaluate(() => {
            window.gridGen = 4;
            window.gridDelay = 600;
            window.waitingSeen = false;
            $('#grid').DataTable().destroy();
            $('#grid tbody').empty();
            window.buildGrid();
        });
        const seen = await page.evaluate(() => window.waitingSeen);
        await wait(SETTLE_MS);
        const skeleton = await page.evaluate(() => ({
            rows: $('#grid tbody tr.dt-skel').length,
            loading: $('#grid').closest('.dataTables_wrapper').hasClass('dt-loading'),
        }));
        await loaded(page, 4);
        if (skeleton.rows !== 5 || !skeleton.loading) {
            throw new Error('no skeleton after the loading delay (rows=' + skeleton.rows + ', dt-loading=' + skeleton.loading + ')');
        }
        if (!seen) {
            throw new Error('no dt-waiting class on the first load after the rebuild');
        }
    });

    await check('rebuild that aborts a request in flight still shows the waiting line', async () => {
        // The old grid's request answers last: 1200 ms against 300 ms.
        await page.evaluate(() => {
            window.gridGen = 5;
            window.gridDelay = 1200;
            window.aborted = 0;
            $('#grid').DataTable().draw(false);
        });
        await page.waitForFunction(() => $('#grid').attr('aria-busy') === 'true');
        await wait(SETTLE_MS);
        const bar = await page.evaluate(() => ({
            loading: $('#grid').closest('.dataTables_wrapper').hasClass('dt-loading'),
            skel: $('#grid tbody tr.dt-skel').length,
            rows: $('#grid tbody tr:visible td').first().text(),
        }));
        if (!bar.loading || bar.skel || bar.rows.indexOf('Lab g4-') !== 0) {
            throw new Error('no loading bar over the shown rows (dt-loading=' + bar.loading + ', skeleton=' + bar.skel + ', first=' + bar.rows + ')');
        }
        await page.evaluate(() => {
            window.waitingSeen = false;
            window.gridGen = 6;
            window.gridDelay = 300;
            $('#grid').DataTable().destroy();
            $('#grid tbody').empty();
            window.buildGrid();
        });
        const seen = await page.evaluate(() => window.waitingSeen);
        await loaded(page, 6);
        if (!seen) {
            throw new Error('no dt-waiting class after the aborted request');
        }
        // Past the old answer's time, the new rows must still show.
        await wait(1200);
        const state = await page.evaluate(() => ({
            aborted: window.aborted,
            first: $('#grid tbody td').first().text(),
        }));
        if (state.aborted !== 1) {
            throw new Error('old request not aborted (aborted=' + state.aborted + ')');
        }
        if (state.first.indexOf('Lab g6-') !== 0) {
            throw new Error('old answer drew its rows into the new grid: ' + state.first);
        }
    });

    await check('old instance ending late leaves the rebuilt grid loading', async () => {
        await page.evaluate(() => {
            window.gridGen = 13;
            window.gridDelay = 0;
            window.buildGrid();
        });
        await loaded(page, 13);
        await page.evaluate(() => {
            window.oldSettings = $('#grid').DataTable().settings()[0];
            window.gridGen = 14;
            window.gridDelay = 1000;
            $('#grid').DataTable().destroy();
            $('#grid tbody').empty();
            window.buildGrid();
        });
        await wait(SETTLE_MS);
        const state = await page.evaluate(() => {
            // DataTables fires this from _fnProcessingDisplay(settings, false).
            $('#grid').trigger('processing.dt', [window.oldSettings, false]);
            window.oldSettings = null;
            return {
                busy: $('#grid').attr('aria-busy'),
                skel: $('#grid tbody tr.dt-skel').length,
                loading: $('#grid').closest('.dataTables_wrapper').hasClass('dt-loading'),
            };
        });
        await loaded(page, 14);
        if (state.busy !== 'true' || state.skel !== 5 || !state.loading) {
            throw new Error('old instance ended the new load (aria-busy=' + state.busy + ', skeleton=' + state.skel + ', dt-loading=' + state.loading + ')');
        }
    });

    for (const fail of ['403', 'null']) {
        await check(`late ${fail === '403' ? 'HTTP 403' : 'null answer'} of an older draw keeps the newer rows`, async () => {
            const gen = fail === '403' ? 10 : 11;
            await page.evaluate((g) => {
                window.gridGen = g - 2;
                window.gridDelay = 0;
                window.gridEmpty = false;
                window.gridFail = '';
                window.buildGrid();
            }, gen);
            await loaded(page, gen - 2);
            allowNullThrow = fail === 'null' && build === '1.10.7';
            // The older draw fails after 600 ms. The newer one answers at once.
            await page.evaluate((g, f) => {
                window.allowNullThrow = f === 'null' && $.fn.dataTable.version === '1.10.7';
                window.gridDelay = 600;
                window.gridFail = f;
                $('#grid').DataTable().draw(false);
                window.gridGen = g;
                window.gridDelay = 0;
                window.gridFail = '';
                $('#grid').DataTable().draw(false);
            }, gen, fail);
            await loaded(page, gen);
            await wait(600 + SETTLE_MS);
            const state = await page.evaluate(() => ({
                error: $('#grid tbody tr.dt-error').text(),
                first: $('#grid tbody td').first().text(),
            }));
            await page.evaluate(() => { window.allowNullThrow = false; });
            allowNullThrow = false;
            if (state.error) {
                throw new Error('older failure replaced the newer rows: ' + state.error);
            }
            if (fail === '403' && state.first.indexOf('Lab g' + gen + '-') !== 0) {
                throw new Error('newer rows gone: ' + state.first);
            }
        });
    }

    for (const fail of ['403', 'null']) {
        await check(`current ${fail === '403' ? 'HTTP 403' : 'null answer'} shows the failure row`, async () => {
            await page.evaluate(() => {
                window.gridGen = 12;
                window.gridDelay = 0;
                window.gridEmpty = false;
                window.gridFail = '';
                window.buildGrid();
            });
            await loaded(page, 12);
            allowNullThrow = fail === 'null' && build === '1.10.7';
            await page.evaluate((f) => {
                window.allowNullThrow = f === 'null' && $.fn.dataTable.version === '1.10.7';
                window.gridFail = f;
                $('#grid').DataTable().draw(false);
                window.gridFail = '';
            }, fail);
            await page.waitForFunction(() => $('#grid tbody tr.dt-error').length === 1, { timeout: 5000 });
            await wait(SETTLE_MS);
            const state = await page.evaluate(() => ({
                text: $('#grid tbody tr.dt-error').text(),
                retry: $('#grid tbody tr.dt-error a.dt-retry').length,
                busy: $('#grid').attr('aria-busy'),
                skel: $('#grid tbody tr.dt-skel').length,
            }));
            await page.evaluate(() => { window.allowNullThrow = false; });
            allowNullThrow = false;
            const want = fail === '403' ? 'You do not have access to this data.' : 'Could not load the data.';
            if (state.text.indexOf(want) !== 0) {
                throw new Error('failure row says: ' + state.text);
            }
            if (fail === 'null' && state.retry !== 1) {
                throw new Error('no Try again link');
            }
            if (state.busy !== 'false' || state.skel) {
                throw new Error('loading state left after the failure');
            }
        });
    }

    await check('grid destroyed before its failure row keeps the new content', async () => {
        await page.evaluate(() => {
            window.gridGen = 15;
            window.gridDelay = 0;
            window.gridFail = '';
            window.gridEmpty = false;
            window.buildGrid();
        });
        await loaded(page, 15);
        allowNullThrow = build === '1.10.7';
        await page.evaluate(() => {
            window.allowNullThrow = $.fn.dataTable.version === '1.10.7';
            window.destroyOnNull = true;
            window.gridFail = 'null';
            $('#grid').DataTable().draw(false);
            window.gridFail = '';
        });
        await page.waitForFunction(() => !window.destroyOnNull, { timeout: 5000 });
        await wait(SETTLE_MS);
        const state = await page.evaluate(() => ({
            error: $('#grid tbody tr.dt-error').text(),
            first: $('#grid tbody td').first().text(),
        }));
        await page.evaluate(() => { window.allowNullThrow = false; });
        allowNullThrow = false;
        if (state.error || state.first !== 'Replacement') {
            throw new Error('failure row drew over the destroyed grid: ' + (state.error || state.first));
        }
    });

    await check('grid destroyed within the loading delay keeps the new content', async () => {
        await page.evaluate(() => {
            if ($.fn.dataTable.isDataTable('#grid')) {
                $('#grid').DataTable().destroy();
            }
            $('#grid tbody').empty();
            window.gridGen = 16;
            window.gridDelay = 800;
            window.buildLegacyGrid();
            // Destroyed at once, well inside the 200 ms loading delay.
            $('#grid').DataTable().destroy();
            $('#grid tbody').html('<tr><td>Replacement</td><td>row</td></tr>');
        });
        await wait(SETTLE_MS);
        const state = await page.evaluate(() => ({
            skel: $('#grid tbody tr.dt-skel').length,
            first: $('#grid tbody tr:visible td').first().text(),
        }));
        if (state.skel || state.first !== 'Replacement') {
            throw new Error('skeleton timer fired after destroy (skeleton=' + state.skel + ', first=' + state.first + ')');
        }
    });

    await check('loaded empty grid gets no waiting line on a redraw', async () => {
        await page.evaluate(() => {
            window.gridGen = 7;
            window.gridDelay = 0;
            window.gridEmpty = true;
            window.buildGrid();
        });
        await loadedEmpty(page);
        const before = await page.evaluate(() => {
            window.gridDelay = 300;
            window.waitingSeen = false;
            var count = window.draws;
            $('#grid').DataTable().draw(false);
            return count;
        });
        // The redraw must really happen: busy first, then one more draw.
        await page.waitForFunction(() => $('#grid').attr('aria-busy') === 'true', { timeout: 5000 });
        await page.waitForFunction((n) => window.draws > n && $('#grid').attr('aria-busy') === 'false', { timeout: 5000 }, before);
        await loadedEmpty(page);
        const seen = await page.evaluate(() => window.waitingSeen);
        if (seen) {
            throw new Error('dt-waiting class on a redraw of a loaded grid');
        }
    });

    await page.close();
    return failures;
}

(async () => {
    const browser = await puppeteer.launch({
        executablePath: findChrome(),
        headless: true,
        args: ['--no-sandbox'],
    });
    let failed = 0;
    try {
        for (const build of Object.keys(BUILDS)) {
            const failures = await runBuild(browser, build);
            failed += failures.length;
            failures.filter((f) => f.startsWith('page error') || f.startsWith('version:')).forEach((f) => console.log(`  FAIL ${build}  ${f}`));
        }
    } finally {
        await browser.close();
    }
    if (failed) {
        console.log(`${failed} failure(s)`);
        process.exit(1);
    }
    console.log('All DataTables re-init checks passed.');
})();
