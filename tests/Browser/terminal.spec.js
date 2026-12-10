import { randomBytes } from 'node:crypto';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { expect, test as base } from '@playwright/test';

const email = 'paper-browser@example.test';
const password = 'paper-browser-password';
const mobileOptions = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };

const test = base.extend({
    device: async ({ browser }, use) => {
        const pages = [];
        try {
            await use(async (options) => {
                const page = await browser.newPage(options);
                pages.push(page);
                return page;
            });
        } finally {
            await Promise.all(pages.map((page) => page.close()));
        }
    },
    terminal: async ({}, use) => {
        const directory = await mkdtemp(join(tmpdir(), 'paper-terminal-'));
        const database = join(directory, 'browser.sqlite');
        const env = {
            ...process.env,
            APP_ENV: 'local',
            APP_DEBUG: 'false',
            APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
            APP_URL: 'http://127.0.0.1',
            BCRYPT_ROUNDS: '4',
            CACHE_STORE: 'array',
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: database,
            DB_URL: '',
            PAPER_QUOTE_FRESHNESS_SECONDS: '15',
            SESSION_COOKIE: 'paper_terminal_session',
            SESSION_DRIVER: 'database',
        };
        let server;

        try {
            await writeFile(database, '');
            const artisan = (args, input) => execFileSync('php', ['artisan', ...args], { env, input });
            const replay = (step) => artisan(['paper:replay', step]);
            artisan(['migrate', '--force']);
            artisan(['paper:account', email, '--name=瀏覽器驗收帳戶'], password + '\n' + password + '\n');
            replay('day-open');
            if (process.env.PAPER_E2E_UPGRADE === '1') {
                const status = String(replay('--status'));
                artisan([
                    'migrate:rollback', '--force',
                    '--path=database/migrations/2026_01_01_000210_create_paper_market_trades_table.php',
                    '--path=database/migrations/2026_01_01_000300_add_paper_order_version_and_queue.php',
                ]);
                artisan(['migrate', '--force']);
                replay('--backfill');
                expect(String(replay('--status'))).toBe(status);
            }

            const router = resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
            server = spawn('php', ['-S', '127.0.0.1:0', router], {
                cwd: resolve('public'),
                env,
                stdio: ['ignore', 'ignore', 'pipe'],
            });
            const url = await new Promise((resolveUrl, reject) => {
                let output = '';
                server.once('error', reject);
                server.once('exit', (code) => reject(new Error('交易台啟動失敗（' + code + '）\n' + output)));
                server.stderr.on('data', (chunk) => {
                    const match = String(chunk).match(/\((http:\/\/127\.0\.0\.1:\d+)\) started/);
                    if (match) resolveUrl(match[1]);
                    else if (!output.includes('Accepted')) output += chunk;
                });
            });

            function importTaifex() {
                const archive = process.env.PAPER_E2E_TAIFEX_ARCHIVE;
                if (archive) {
                    artisan(['paper:import-taifex', resolve(archive)]);
                    return;
                }

                const sample = [
                    ['TX-2026-12', '1m', '2026-12-09T13:44:00', '2026-12-09T13:45:00', '日盤', 38627, 38638, 38598, 38633, 1349],
                    ['TX-2027-01', '1m', '2026-12-09T13:43:00', '2026-12-09T13:44:00', '日盤', 38758, 38758, 38758, 38758, 1],
                    ['TX-2026-12', '1d', '2026-12-09T00:00:00', '2026-12-10T00:00:00', '日夜合併', 39100, 39159, 38281, 38633, 89427],
                    ['TX-2027-01', '1d', '2026-12-09T00:00:00', '2026-12-10T00:00:00', '日夜合併', 39211, 39254, 38451, 38758, 491],
                ];
                execFileSync('php', ['-r', `
                    $db = new PDO('sqlite:'.getenv('DB_DATABASE'));
                    $insert = $db->prepare('INSERT INTO paper_taifex_candles
                        (contract_id, interval, time, end_time, trading_date, session, open, high, low, close, volume)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $row) {
                        $insert->execute($row);
                    }
                `], {
                    env,
                    input: JSON.stringify(sample.map(([contract, interval, start, end, ...details]) => [
                        contract, interval, candleEpoch(start), candleEpoch(end), '2026-12-09', ...details,
                    ])),
                });
            }

            function importContinuousTaifex() {
                const archive = join(directory, 'continuous-taifex.zip');
                execFileSync('php', ['tests/Support/taifex-candle-archive.php', archive]);
                artisan(['paper:import-taifex', archive]);
            }

            await use({ url, replay, importTaifex, importContinuousTaifex });
        } finally {
            if (server?.pid && server.exitCode === null && server.signalCode === null) {
                const exited = once(server, 'exit');
                server.kill();
                await exited;
            }
            await rm(directory, { recursive: true, force: true });
        }
    },
});

async function login(page, url) {
    await page.goto(url);
    await page.getByLabel('電子郵件').fill(email);
    await page.getByLabel('密碼').fill(password);
    await page.getByRole('button', { name: '登入', exact: true }).click();
    await expect(page.getByRole('heading', { name: '台指期貨交易台' })).toBeVisible();
    await expect(page.locator('#terminal')).toHaveAttribute('data-account-name', '瀏覽器驗收帳戶');
    await expect(page.locator('.market-state')).toHaveAttribute('data-state', 'live');
}

async function confirmBuyLimit(page, price, quantity, mobile = false) {
    if (mobile) {
        await page.getByRole('group', { name: '手機下單' }).getByRole('button', { name: '買進' }).click();
    }
    const form = mobile ? page.getByRole('dialog') : page.locator('.desktop-ticket');
    await form.getByLabel('限價（點）').fill(String(price));
    await form.getByLabel('口數').fill(String(quantity));
    await form.getByRole('button', { name: '檢查委託' }).click();

    const review = page.getByRole('dialog');
    await expect(review.getByText('2026-12', { exact: true })).toBeVisible();
    await expect(review.getByText('買進', { exact: true })).toBeVisible();
    await expect(review.getByText('新倉', { exact: true })).toBeVisible();
    await expect(review.getByText(String(quantity) + ' 口', { exact: true })).toBeVisible();
    await review.getByRole('button', { name: '確認送出' }).click();
}

function orderRow(page, id) {
    return page.locator('#panel-orders [data-order-id="' + id + '"]');
}

async function cancelOrder(page, id) {
    await orderRow(page, id).getByRole('button', { name: '撤單', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: '確認撤單' }).click();
    await expect(orderRow(page, id).getByText('已撤單', { exact: true })).toBeVisible();
}

async function account(page, url) {
    const response = await page.request.get(url + '/api/account');
    expect(response.ok()).toBe(true);

    return await response.json();
}

function chart(page) {
    return page.getByTestId('candle-chart');
}

async function plotPoint(page, xRatio = 0.5, yRatio = 0.5) {
    const plot = page.getByTestId('chart-plot');
    await plot.scrollIntoViewIfNeeded();
    const box = await plot.boundingBox();
    expect(box).not.toBeNull();

    return { x: Math.round(box.x + box.width * xRatio), y: Math.round(box.y + box.height * yRatio) };
}

async function touchGesture(page, start, end) {
    const client = await page.context().newCDPSession(page);
    await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: start });
    for (const progress of [0.25, 0.5, 0.75, 1]) {
        await client.send('Input.dispatchTouchEvent', {
            type: 'touchMove',
            touchPoints: start.map((point, index) => ({
                x: point.x + (end[index].x - point.x) * progress,
                y: point.y + (end[index].y - point.y) * progress,
            })),
        });
    }
    await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await client.detach();
}

function candleEpoch(value) {
    return Date.parse(value + '+08:00') / 1000;
}

async function openChartTicket(page, direction) {
    await chart(page).getByRole('button', { name: `圖上${direction}`, exact: true }).click();
    return page.getByRole('dialog');
}

test('訪客拒絕存取，兩個瀏覽器工作階段各自登入同一模擬帳戶', async ({ device, terminal }) => {
    const desktop = await device();
    const mobile = await device(mobileOptions);
    const guest = await desktop.request.post(terminal.url + '/api/orders', { data: {} });
    expect(guest.status()).toBe(401);

    await login(desktop, terminal.url);
    await login(mobile, terminal.url);
    expect(await desktop.locator('#terminal').getAttribute('data-account-id'))
        .toBe(await mobile.locator('#terminal').getAttribute('data-account-id'));

    const writeWithoutCsrf = await desktop.request.post(terminal.url + '/api/orders', { data: {} });
    expect(writeWithoutCsrf.status()).toBe(419);

    await desktop.getByRole('button', { name: '登出' }).click();
    await expect(desktop.getByRole('button', { name: '登入', exact: true })).toBeVisible();
    expect((await desktop.request.get(terminal.url + '/api/account')).status()).toBe(401);
    expect((await mobile.request.get(terminal.url + '/api/account')).status()).toBe(200);
});

test('桌面與直向手機切換報價月份，辨識等待、過期與原始行情時間', async ({ device, terminal }) => {
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const mobile = await device(mobileOptions);
    for (const page of [desktop, mobile]) {
        await login(page, terminal.url);
        await expect(page.getByText('模擬交易', { exact: true })).toBeVisible();
        await expect(page.getByText('日盤', { exact: true })).toBeVisible();
        await expect(page.getByRole('table', { name: '五檔價量' }).locator('tbody tr')).toHaveCount(5);
        await page.getByLabel('契約月份').selectOption('TX-2027-01');
        await expect(page.locator('.market-state')).toHaveAttribute('data-state', 'waiting');
        await expect(page.locator('.last-price')).toHaveText('—');
    }

    await expect(desktop.locator('.desktop-ticket')).toBeVisible();
    await expect(desktop.locator('#panel-orders')).toBeVisible();
    await expect(desktop.locator('#panel-positions')).toBeVisible();
    await expect(mobile.locator('.desktop-ticket')).toBeHidden();
    expect(await mobile.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);

    terminal.replay('day-next-month');
    for (const page of [desktop, mobile]) {
        await expect(page.locator('.market-state')).toHaveAttribute('data-state', 'live');
        await expect(page.locator('.last-price')).toHaveText('22,100');
        await expect(page.locator('.quote-time time')).toHaveAttribute('datetime', '2026-12-15T09:00:03+08:00');
    }

    terminal.replay('day-stale');
    for (const page of [desktop, mobile]) {
        await expect(page.locator('.market-state')).toHaveAttribute('data-state', 'stale');
        await expect(page.locator('.last-price')).toHaveText('22,100');
        await expect(page.locator('.quote-time time')).toHaveAttribute('datetime', '2026-12-15T09:00:03+08:00');
    }
    await expect(mobile.getByRole('group', { name: '手機下單' }).getByRole('button', { name: '買進' })).toBeDisabled();
});

test('手機固定買進入口送出確認單並撤銷剩餘口數', async ({ device, terminal }) => {
    const phone = await device(mobileOptions);
    await login(phone, terminal.url);
    await confirmBuyLimit(phone, 22001, 3, true);
    await expect(orderRow(phone, 1).getByText('部分成交', { exact: true })).toBeVisible();
    await cancelOrder(phone, 1);

    const saved = await account(phone, terminal.url);
    expect(saved.orders).toMatchObject([{
        id: 1, filled_quantity: 1, remaining_quantity: 0, cancelled_quantity: 2, status: 'cancelled',
    }]);
    expect(saved.fills).toMatchObject([{ order_id: 1, price: 22001, quantity: 1 }]);
    expect(saved.positions).toMatchObject([{ contract_id: 'TX-2026-12', direction: 'long', quantity: 1 }]);
});

test('送出後回應中斷，回到前景用原識別取回結果', async ({ page, terminal }) => {
    await login(page, terminal.url);
    let lookupCount = 0;
    let command;
    await page.route('**/api/commands/*', async (route) => {
        lookupCount += 1;
        expect(route.request().url()).toContain(command);
        if (lookupCount === 1) await route.abort();
        else await route.continue();
    });
    await page.route('**/api/orders', async (route) => {
        command = route.request().postDataJSON().command_id;
        const response = await route.fetch();
        expect(response.ok()).toBe(true);
        await route.abort();
    });

    await confirmBuyLimit(page, 22001, 3);
    await expect(page.getByText('結果待確認', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: '查詢結果' })).toBeEnabled();
    await expect.poll(() => lookupCount).toBe(1);
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.locator('.command-banner')).toHaveAttribute('data-result', 'accepted');
    expect((await account(page, terminal.url)).orders).toHaveLength(1);
});

test('查無指令後重整，以原識別與內容手動重試，雙重抵達只建立一筆', async ({ page, terminal }) => {
    await login(page, terminal.url);
    const requests = [];
    await page.route('**/api/orders', async (route) => {
        requests.push(route.request().postDataJSON());
        if (requests.length === 1) {
            await route.abort();
            return;
        }

        const [response, duplicate] = await Promise.all([route.fetch(), route.fetch()]);
        expect(await response.json()).toEqual(await duplicate.json());
        await route.fulfill({ response });
    });

    await confirmBuyLimit(page, 22001, 3);
    const retry = page.getByRole('button', { name: '使用原指令重試' });
    await expect(retry).toBeEnabled();
    expect((await account(page, terminal.url)).orders).toHaveLength(0);

    await page.reload();
    await expect(retry).toBeEnabled();
    expect(requests).toHaveLength(1);
    await retry.click();

    await expect(page.locator('.command-banner')).toHaveAttribute('data-result', 'accepted');
    expect(requests).toEqual([requests[0], requests[0]]);
    expect((await account(page, terminal.url)).orders).toHaveLength(1);
});

test('日盤與跨午夜夜盤由桌面下單，手機核對成交、撤銷及持倉', async ({ device, terminal }) => {
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);
    await login(desktop, terminal.url);
    await login(phone, terminal.url);
    await chart(desktop).getByRole('button', { name: '4 小時', exact: true }).click();
    await expect(desktop.getByTestId('chart-plot')).toHaveAttribute('data-latest-time', String(candleEpoch('2026-12-15T08:45:00')));

    await confirmBuyLimit(desktop, 22001, 3);
    await expect(orderRow(phone, 1)).toContainText('2026-12-15 日盤');
    await cancelOrder(phone, 1);
    await expect(orderRow(desktop, 1).getByText('已撤單', { exact: true })).toBeVisible();

    terminal.replay('night-open');
    await expect(desktop.getByText('夜盤', { exact: true })).toBeVisible();
    await expect(desktop.getByTestId('chart-plot')).toHaveAttribute('data-latest-time', String(candleEpoch('2026-12-15T23:00:00')));
    const ticket = await openChartTicket(desktop, '買進');
    await ticket.getByLabel('限價（點）').fill('22015');
    await ticket.getByLabel('口數').fill('3');
    await ticket.getByRole('button', { name: '檢查委託' }).click();
    await ticket.getByRole('button', { name: '確認送出' }).click();
    await expect(orderRow(phone, 2)).toContainText('2026-12-16 夜盤');

    terminal.replay('night-after-midnight');
    const snapshot = await (await desktop.request.get(terminal.url + '/api/market/TX-2026-12')).json();
    expect(snapshot.quote.quoted_at).toBe('2026-12-16T00:00:03+08:00');
    expect(snapshot.quote.asks[0]).toEqual({ price: 22015, quantity: 1 });
    await expect(desktop.getByTestId('chart-plot')).toHaveAttribute('data-latest-time', String(candleEpoch('2026-12-15T23:00:00')));
    await expect(desktop.getByTestId('chart-fill-3')).toHaveAttribute('data-time', String(candleEpoch('2026-12-15T23:00:00')));
    await phone.getByRole('button', { name: '成交', exact: true }).click();
    const nightFills = phone.locator('#panel-fills [data-order-id="2"]');
    await expect(nightFills).toHaveCount(2);
    await expect(nightFills.first()).toContainText('22,015 點');
    await expect(nightFills.first()).toContainText('2026-12-16 夜盤');

    await phone.getByRole('button', { name: '委託', exact: true }).click();
    await cancelOrder(phone, 2);
    await phone.getByRole('button', { name: '持倉', exact: true }).click();
    const position = phone.locator('#panel-positions [data-contract-id="TX-2026-12"]');
    await expect(position.getByText('TX 2026-12', { exact: true })).toBeVisible();
    await expect(position.locator('dd').first()).toHaveText('3 口');

    const saved = await account(phone, terminal.url);
    expect(saved.orders).toEqual(expect.arrayContaining([
        expect.objectContaining({
            id: 1, expiry_month: '2026-12', session: 'day', trading_date: '2026-12-15',
            quantity: 3, filled_quantity: 1, cancelled_quantity: 2,
        }),
        expect.objectContaining({
            id: 2, expiry_month: '2026-12', session: 'night', trading_date: '2026-12-16',
            quantity: 3, filled_quantity: 2, cancelled_quantity: 1, remaining_quantity: 0,
        }),
    ]));
    expect(saved.positions).toMatchObject([{ contract_id: 'TX-2026-12', quantity: 3 }]);

    await desktop.reload();
    await expect(orderRow(desktop, 2).getByText('已撤單', { exact: true })).toBeVisible();
    expect(await account(desktop, terminal.url)).toEqual(saved);
});

test('桌面與直向手機瀏覽八種週期、縮放及查看價格資訊', async ({ device, terminal }) => {
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);

    for (const page of [desktop, phone]) {
        await login(page, terminal.url);
        const panel = chart(page);
        const plot = page.getByTestId('chart-plot');
        await expect(page.getByRole('main').getByTestId('candle-chart')).toBeVisible();
        await expect(page.getByRole('table', { name: '五檔價量' })).toBeAttached();
        for (const period of ['1 分', '5 分', '10 分', '30 分', '1 小時', '4 小時', '日線', '週線']) {
            const option = panel.getByRole('button', { name: period, exact: true });
            await option.click();
            await expect(option).toHaveAttribute('aria-pressed', 'true');
            await expect(plot).toHaveAttribute('data-candle-count', /^[1-9]\d*$/);
            await expect(page.getByTestId('chart-ohlc')).toContainText(/開.*高.*低.*收/);
        }

        await panel.getByRole('button', { name: '1 分', exact: true }).click();
        await expect(plot).toHaveAttribute('data-candle-count', /^[1-9]\d*$/);
        const { x, y } = await plotPoint(page);
        const barsBeforeZoom = await plot.getAttribute('data-visible-bars');
        if (page === phone) {
            await touchGesture(page, [{ x: x - 30, y }, { x: x + 30, y }], [{ x: x - 75, y }, { x: x + 75, y }]);
        } else {
            await page.mouse.move(x, y);
            await page.mouse.wheel(0, -450);
        }
        await expect(plot).not.toHaveAttribute('data-visible-bars', barsBeforeZoom);
        await expect(page.getByRole('dialog')).toBeHidden();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    }
});

test('桌面與手機預設顯示已匯入的期交所 K 線，並可切換模擬重播', async ({ device, terminal }) => {
    terminal.importTaifex();
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);

    for (const page of [desktop, phone]) {
        await login(page, terminal.url);
        const sources = chart(page).getByRole('group', { name: 'K 線資料來源' });
        const history = sources.getByRole('button', { name: '期交所歷史', exact: true });
        const replay = sources.getByRole('button', { name: '模擬重播', exact: true });
        const ohlc = page.getByTestId('chart-ohlc');

        await expect(history).toHaveAttribute('aria-pressed', 'true');
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-12-09T13:44:00')));
        await expect(ohlc).toContainText('38,633');
        await expect(chart(page).getByRole('button', { name: '圖上買進' })).toHaveCount(0);

        await chart(page).getByRole('button', { name: '日線', exact: true }).click();
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-12-09T00:00:00')));
        await expect(ohlc).toContainText('39,100');
        await page.getByLabel('契約月份').selectOption('TX-2027-01');
        await expect(ohlc).toContainText('38,758');

        await page.getByLabel('契約月份').selectOption('TX-2026-12');
        await replay.click();
        await expect(replay).toHaveAttribute('aria-pressed', 'true');
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-12-15T00:00:00')));
        await expect(chart(page).getByRole('button', { name: '圖上買進' })).toBeEnabled();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    }

    terminal.replay('expiry');
    await desktop.reload();
    await desktop.getByLabel('契約月份').selectOption('TX-2026-12');
    await expect(chart(desktop).getByRole('button', { name: '期交所歷史', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(desktop.getByTestId('chart-ohlc')).toContainText('38,633');
});

test('桌面與手機向左載入近月連續 K 線並查看換月合約', async ({ device, terminal }) => {
    terminal.importContinuousTaifex();
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);

    for (const page of [desktop, phone]) {
        await login(page, terminal.url);
        const panel = chart(page);
        const button = (name) => panel.getByRole('button', { name, exact: true });
        const plot = page.getByTestId('chart-plot');
        const ohlc = page.getByTestId('chart-ohlc');
        const continuous = panel.getByTestId('chart-continuous');
        const contracts = ohlc.getByTestId('chart-candle-contracts');
        const rollover = plot.getByTestId('chart-rollover');

        await expect(button('期交所歷史')).toHaveAttribute('aria-pressed', 'true');
        await expect(continuous).toHaveText('近月連續');
        await expect(plot).toHaveAttribute('data-candle-count', '500');
        await expect(rollover).toHaveCount(0);
        await button('載入較早資料').click();
        await expect(plot).toHaveAttribute('data-candle-count', '786');
        await expect(panel.getByText('已到歷史起點')).toBeVisible();

        const zoomOut = button('縮小圖表');
        for (let attempt = 0; attempt < 10; attempt++) {
            const bars = await plot.getAttribute('data-visible-bars');
            if (Number(bars) >= 410) break;
            await zoomOut.click();
            await expect(plot).not.toHaveAttribute('data-visible-bars', bars);
        }
        const from = await plotPoint(page, 0.24);
        const to = await plotPoint(page, 0.72);
        if (page === phone) {
            await touchGesture(page, [from], [to]);
        } else {
            await page.mouse.move(from.x, from.y);
            await page.mouse.down();
            await page.mouse.move(to.x, to.y, { steps: 10 });
            await page.mouse.up();
        }
        await expect(rollover).toHaveAttribute('data-time', String(candleEpoch('2026-11-18T15:00:00')));
        await expect(rollover.getByText('換月')).toBeVisible();
        const left = await rollover.evaluate((line) => line.style.left);
        await zoomOut.click();
        await expect.poll(() => rollover.evaluate((line) => line.style.left)).not.toBe(left);

        await button('日線').click();
        await expect(rollover).toHaveAttribute('data-time', String(candleEpoch('2026-11-19T00:00:00')));
        await plot.scrollIntoViewIfNeeded();
        const line = await rollover.boundingBox();
        const pane = await rollover.locator('..').boundingBox();
        const barWidth = pane.width / Number(await plot.getAttribute('data-visible-bars'));
        const x = Math.round(line.x - barWidth);
        const y = Math.round(pane.y + pane.height / 2);
        if (page === phone) {
            await page.touchscreen.tap(x, y);
        } else {
            await page.mouse.move(x, y);
        }
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-11-18T00:00:00')));
        await expect(contracts.locator('dt')).toHaveText('合約');
        await expect(contracts.locator('dd')).toHaveText('TX 2026-11');

        await button('週線').click();
        await expect(rollover).toHaveAttribute('data-time', String(candleEpoch('2026-11-16T00:00:00')));
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-11-16T00:00:00')));
        await expect(contracts.locator('dd')).toHaveText('TX 2026-11 → TX 2026-12');

        const month = page.getByLabel('契約月份');
        await month.selectOption('TX-2027-01');
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-12-07T00:00:00')));
        await expect(button('期交所歷史')).toHaveAttribute('aria-pressed', 'true');
        await expect(continuous).toHaveCount(0);
        await expect(rollover).toHaveCount(0);
        await expect(contracts).toHaveCount(0);

        await month.selectOption('TX-2026-12');
        await expect(continuous).toBeVisible();
        await button('模擬重播').click();
        await expect(button('模擬重播')).toHaveAttribute('aria-pressed', 'true');
        await expect(button('圖上買進')).toBeEnabled();
        await expect(continuous).toHaveCount(0);
        await expect(rollover).toHaveCount(0);
        await expect(contracts).toHaveCount(0);

        await month.selectOption('TX-2026-11');
        await expect(button('期交所歷史')).toHaveAttribute('aria-pressed', 'true');
        await expect(ohlc).toHaveAttribute('data-time', String(candleEpoch('2026-11-16T00:00:00')));
        await expect(continuous).toHaveCount(0);
        await expect(rollover).toHaveCount(0);
        await expect(button('模擬重播')).toBeVisible();
        await button('模擬重播').click();
        await expect(button('圖上買進')).toBeDisabled();

        await month.selectOption('TX-2026-12');
        await expect(button('模擬重播')).toHaveAttribute('aria-pressed', 'true');
        await expect(button('圖上買進')).toBeEnabled();
    }
});

test('歷史插入維持可見時間，切換隔離舊回應並在跨頁重播補齊 K 線', async ({ page, terminal }) => {
    await login(page, terminal.url);
    const plot = page.getByTestId('chart-plot');
    const button = (name) => chart(page).getByRole('button', { name, exact: true });
    const minute = /\/api\/market\/TX-2026-12\/candles\?interval=1m(?:&.*)?$/;
    await button('1 分').click();
    const dayOpen = candleEpoch('2026-12-15T09:00:00');
    await expect(plot).toHaveAttribute('data-latest-time', String(dayOpen));
    await expect(page.getByTestId('chart-ohlc')).toContainText('22,000');

    let releaseHistory;
    let historyRequested = false;
    let historyFulfilled = false;
    const historyGate = new Promise((resolve) => { releaseHistory = resolve; });
    await page.route(minute, async (route) => {
        if (!new URL(route.request().url()).searchParams.has('cursor') || historyRequested) return route.continue();
        historyRequested = true;
        const response = await route.fetch();
        await historyGate;
        await route.fulfill({ response });
        historyFulfilled = true;
    });

    try {
        const from = await plotPoint(page, 0.19);
        const to = await plotPoint(page, 0.82);
        for (let drag = 0; !historyRequested && drag < 8; drag++) {
            await page.mouse.move(from.x, from.y);
            await page.mouse.down();
            await page.mouse.move(to.x, to.y, { steps: 14 });
            await page.mouse.up();
            await page.waitForTimeout(100);
        }
        await expect.poll(() => historyRequested).toBe(true);
        const visibleTo = await plot.getAttribute('data-visible-to');
        const count = Number(await plot.getAttribute('data-candle-count'));
        releaseHistory();
        await expect.poll(() => historyFulfilled).toBe(true);
        await expect.poll(async () => Number(await plot.getAttribute('data-candle-count'))).toBeGreaterThan(count);
        await expect(plot).toHaveAttribute('data-visible-to', visibleTo);
    } finally {
        releaseHistory();
        await page.unroute(minute);
    }

    await page.mouse.move(5, 100);
    terminal.replay('day-trade-only');
    await expect(page.getByTestId('chart-ohlc')).toContainText('21,995');
    await expect(plot).toHaveAttribute('data-latest-time', String(dayOpen));
    await expect(page.locator('.quote-time time')).toHaveAttribute('datetime', '2026-12-15T09:00:00+08:00');
    terminal.replay('day-disconnected');
    await expect(page.locator('.market-state')).toHaveAttribute('data-state', 'disconnected');
    await expect(plot).toHaveAttribute('data-latest-time', String(dayOpen));

    let releaseOld;
    let oldRequested = false;
    let oldReleased = false;
    const oldGate = new Promise((resolve) => { releaseOld = resolve; });
    await page.route('**/api/market/TX-2026-12/candles?interval=30m', async (route) => {
        oldRequested = true;
        const response = await route.fetch();
        await oldGate;
        await route.fulfill({ response }).catch(() => {});
        oldReleased = true;
    });
    try {
        await button('30 分').click();
        await expect.poll(() => oldRequested).toBe(true);
        await page.getByLabel('契約月份').selectOption('TX-2027-01');
        await button('1 分').click();
        await expect(chart(page)).toContainText('2027-01');
        await expect(plot).toHaveAttribute('data-latest-time', /^[1-9]\d+$/);
        const latestJanuary = await plot.getAttribute('data-latest-time');
        releaseOld();
        await expect.poll(() => oldReleased).toBe(true);
        await expect(plot).toHaveAttribute('data-latest-time', latestJanuary);
        await expect(button('1 分')).toHaveAttribute('aria-pressed', 'true');
    } finally {
        releaseOld();
    }

    const beforeJump = Number(await plot.getAttribute('data-candle-count'));
    const pages = new Set();
    page.on('response', (response) => {
        const url = new URL(response.url());
        if (url.pathname.endsWith('/TX-2027-01/candles') && url.searchParams.has('cursor')) {
            pages.add(url.searchParams.get('cursor'));
        }
    });
    terminal.replay('holiday');
    await expect(plot).toHaveAttribute('data-latest-time', String(candleEpoch('2026-12-16T13:30:00')));
    await expect.poll(() => pages.size).toBeGreaterThanOrEqual(2);
    await expect(plot).toHaveAttribute('data-candle-count', String(beforeJump + 3));
    const { candles } = await (await page.request.get(terminal.url + '/api/market/TX-2027-01/candles?interval=1m')).json();
    expect(candles).toEqual([]);
    await expect(page.getByTestId('chart-ohlc')).toContainText('22,119');
    await button('週線').click();
    await chart(page).getByRole('button', { name: '載入較早資料' }).click();
    await expect(chart(page).getByText('已到歷史起點', { exact: true })).toBeVisible();
});

test('桌面右鍵與手機觸控帶入限價，圖上平倉扣除保留量', async ({ device, terminal }) => {
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);

    for (const page of [desktop, phone]) {
        await login(page, terminal.url);
        await expect(page.getByTestId('chart-plot')).toHaveAttribute('data-candle-count', /^[1-9]\d*$/);
        if (page === phone) {
            await chart(page).getByRole('button', { name: '觸控選價' }).click();
            const point = await plotPoint(page);
            await page.touchscreen.tap(point.x, point.y);
        } else {
            const point = await plotPoint(page);
            await page.mouse.click(point.x, point.y, { button: 'right' });
        }
        await chart(page).getByRole('button', { name: '以此價賣出' }).click();
        const ticket = page.getByRole('dialog');
        const price = Number(await ticket.getByLabel('限價（點）').inputValue());
        expect(Number.isInteger(price) && price > 0).toBe(true);
        await ticket.getByRole('button', { name: '檢查委託' }).click();
        await expect(ticket.getByText('2026-12', { exact: true })).toBeVisible();
        await expect(ticket.getByText('賣出', { exact: true })).toBeVisible();
        await expect(ticket.getByText(`${price.toLocaleString('en-US')} 點`, { exact: true })).toBeVisible();
        await ticket.getByRole('button', { name: '關閉確認視窗' }).click();
        expect((await account(page, terminal.url)).orders).toHaveLength(0);
    }

    const buy = await openChartTicket(desktop, '買進');
    await buy.getByLabel('限價（點）').fill('22002');
    await buy.getByLabel('口數').fill('3');
    await buy.getByRole('button', { name: '檢查委託' }).click();
    await buy.getByRole('button', { name: '確認送出' }).click();
    await expect(orderRow(desktop, 1)).toContainText('全部成交');

    const closeButton = (page) => chart(page).getByRole('button', { name: /^平多/ });
    await closeButton(desktop).click();
    const close = desktop.getByRole('dialog');
    await expect(close.getByLabel('口數')).toHaveValue('3');
    await close.getByLabel('口數').fill('1');
    await close.getByLabel('限價（點）').fill('22010');
    await close.getByRole('button', { name: '檢查委託' }).click();
    await expect(close.getByText('平倉', { exact: true })).toBeVisible();
    await expect(close.getByText('賣出', { exact: true })).toBeVisible();
    await close.getByRole('button', { name: '確認送出' }).click();
    await expect(orderRow(desktop, 2)).toContainText('22,010');

    await expect.poll(async () => (await account(phone, terminal.url)).positions[0].available_quantity).toBe(2);
    await expect(closeButton(phone)).toContainText('2');
    await closeButton(phone).click();
    await expect(phone.getByRole('dialog').getByLabel('口數')).toHaveValue('2');
    await phone.getByRole('dialog').getByRole('button', { name: '關閉確認視窗' }).click();

    terminal.replay('day-stale');
    await expect(chart(phone).getByRole('button', { name: '圖上買進' })).toBeDisabled();
    await expect(chart(phone)).toContainText('有效行情');
    terminal.replay('day-close');
    await expect(chart(phone)).toContainText('休市');
});

test('跨裝置選擇同價掛單撤單，成交標記依月份及週期定位', async ({ device, terminal }) => {
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);
    await login(desktop, terminal.url);
    await login(phone, terminal.url);
    await confirmBuyLimit(desktop, 22001, 3);
    await expect(orderRow(desktop, 1)).toContainText('部分成交');
    await confirmBuyLimit(desktop, 22001, 2);
    await expect(orderRow(desktop, 2)).toContainText('22,001');

    await phone.getByTestId('chart-orders-at-22001').click();
    await phone.getByTestId('chart-select-order-2').click();
    const amendment = await dragOrderPrice(phone, 2, true);
    await expect(amendment.getByText('#2', { exact: true })).toBeVisible();
    await amendment.getByRole('button', { name: '取消改價' }).click();
    await phone.getByTestId('chart-orders-at-22001').click();
    await chart(phone).getByRole('button', { name: '撤單 #1', exact: true }).click();
    const review = phone.getByRole('dialog');
    await expect(review.getByText('#1', { exact: true })).toBeVisible();
    await expect(review.getByText('2 口', { exact: true })).toBeVisible();
    await review.getByRole('button', { name: '確認撤單' }).click();
    await expect(orderRow(desktop, 1)).toContainText('已撤單');
    await expect(phone.getByTestId('chart-order-2')).toBeVisible();
    await expect(phone.getByTestId('chart-fill-1')).toBeVisible();

    await chart(phone).getByRole('button', { name: '日線', exact: true }).click();
    await expect(phone.getByTestId('chart-fill-1')).toHaveAttribute('data-time', String(candleEpoch('2026-12-15T00:00:00')));
    terminal.replay('day-next-month');
    await phone.getByLabel('契約月份').selectOption('TX-2027-01');
    await expect(phone.getByTestId('chart-fill-1')).toHaveCount(0);
    await expect(phone.getByTestId('chart-order-2')).toHaveCount(0);
    await expect(phone.locator('.market-state')).toHaveAttribute('data-state', 'live');
    await chart(phone).getByRole('button', { name: '1 分', exact: true }).click();
    const ticket = await openChartTicket(phone, '買進');
    await ticket.getByLabel('委託種類').selectOption('market');
    await ticket.getByRole('button', { name: '檢查委託' }).click();
    await ticket.getByRole('button', { name: '確認送出' }).click();

    const fill = phone.getByTestId('chart-fill-2');
    const time = candleEpoch('2026-12-15T09:00:00');
    await expect(fill).toHaveAttribute('data-time', String(time));
    await expect(fill).toBeVisible();
    const { candles, fills } = await (await phone.request.get(terminal.url + '/api/market/TX-2027-01/candles?interval=1m')).json();
    expect(candles.some((candle) => candle.time === time)).toBe(false);
    expect(fills).toMatchObject([{ id: 2, time, price: 22101, quantity: 1 }]);
});

async function dragOrderPrice(page, id, mobile = false, offset = 45) {
    const line = page.getByTestId(`chart-order-${id}`);
    await expect(line).toBeVisible();
    await line.scrollIntoViewIfNeeded();
    const bounds = await line.boundingBox();
    const from = { x: Math.round(bounds.x + bounds.width / 2), y: Math.round(bounds.y + bounds.height / 2) };
    const to = { x: from.x, y: from.y + offset };

    if (mobile) {
        await touchGesture(page, [from], [to]);
    } else {
        await page.mouse.move(from.x, from.y);
        await page.mouse.down();
        await page.mouse.move(to.x, to.y, { steps: 10 });
        await page.mouse.up();
    }

    const review = page.getByRole('dialog');
    await expect(review.getByRole('heading', { name: '確認改價' })).toBeVisible();
    return review;
}

test('桌面圖上送單，兩種裝置預覽改價，採用伺服器結果並從手機撤單', async ({ device, terminal }) => {
    const desktop = await device({ viewport: { width: 1440, height: 900 } });
    const phone = await device(mobileOptions);
    await login(desktop, terminal.url);
    await login(phone, terminal.url);
    const order = await openChartTicket(desktop, '買進');
    await order.getByLabel('限價（點）').fill('22001');
    await order.getByLabel('口數').fill('3');
    await order.getByRole('button', { name: '檢查委託' }).click();
    await order.getByRole('button', { name: '確認送出' }).click();
    await expect(orderRow(desktop, 1)).toContainText('部分成交');

    const preview = await dragOrderPrice(desktop, 1);
    await expect(preview.getByText('#1', { exact: true })).toBeVisible();
    await expect(preview.getByText('22,001 點', { exact: true })).toBeVisible();
    await preview.getByRole('button', { name: '取消改價' }).click();
    const initial = (await account(desktop, terminal.url)).orders[0];
    expect(initial).toMatchObject({ limit_price: 22001, remaining_quantity: 2 });

    const amendment = await dragOrderPrice(phone, 1, true);
    await amendment.getByRole('button', { name: '確認改價' }).click();
    await expect(phone.locator('.command-banner')).toHaveAttribute('data-result', 'accepted');
    const saved = (await account(phone, terminal.url)).orders[0];
    expect(saved.limit_price).toBeLessThan(initial.limit_price);
    expect(saved).toMatchObject({ id: initial.id, version: initial.version + 1, filled_quantity: 1, remaining_quantity: 2 });
    await expect(orderRow(desktop, 1)).toContainText(saved.limit_price.toLocaleString('en-US'));

    await phone.getByTestId('chart-order-1').tap();
    await chart(phone).getByRole('button', { name: '撤單 #1', exact: true }).click();
    await phone.getByRole('dialog').getByRole('button', { name: '確認撤單' }).click();
    await expect(orderRow(desktop, 1)).toContainText('已撤單');
    await expect(phone.getByTestId('chart-order-1')).toHaveCount(0);
    await expect(phone.getByTestId('chart-fill-1')).toBeVisible();
});

test('改價遇部分成交須重新確認，逾時查原指令並以同內容重送', async ({ page, terminal }) => {
    await login(page, terminal.url);
    const ticket = await openChartTicket(page, '賣出');
    await ticket.getByLabel('限價（點）').fill('22000');
    await ticket.getByLabel('口數').fill('10');
    await ticket.getByRole('button', { name: '檢查委託' }).click();
    await ticket.getByRole('button', { name: '確認送出' }).click();

    const review = await dragOrderPrice(page, 1, false, -30);
    await expect(review.getByText('10 口', { exact: true })).toBeVisible();
    terminal.replay('day-recovered');
    await expect.poll(async () => (await account(page, terminal.url)).orders[0].remaining_quantity).toBe(1);
    await review.getByRole('button', { name: '確認改價' }).click();
    await expect(review).toContainText('委託已變更');
    await expect(review.getByText('1 口', { exact: true })).toBeVisible();
    const first = (await account(page, terminal.url)).orders[0];
    expect(first).toMatchObject({ limit_price: 22000, filled_quantity: 9, remaining_quantity: 1 });

    const requests = [];
    const lookups = [];
    await page.route('**/api/commands/*', async (route) => {
        lookups.push(route.request().url());
        await route.continue();
    });
    await page.route('**/api/orders/1/amend', async (route) => {
        requests.push(route.request().postDataJSON());
        if (requests.length === 1) return route.abort();
        const response = await route.fetch();
        const duplicate = await route.fetch();
        expect(await duplicate.json()).toEqual(await response.json());
        await route.fulfill({ response });
    });
    await review.getByRole('button', { name: '確認改價' }).click();
    await expect(page.getByText('結果待確認', { exact: true })).toBeVisible();
    const retry = page.getByRole('button', { name: '使用原指令重試' });
    await expect(retry).toBeEnabled();
    expect(lookups.some((url) => url.endsWith(requests[0].command_id))).toBe(true);
    await retry.click();

    await expect(page.locator('.command-banner')).toHaveAttribute('data-result', 'accepted');
    expect(requests).toEqual([requests[0], requests[0]]);
    expect(requests[0]).toMatchObject({ version: first.version });
    const final = await account(page, terminal.url);
    expect(final.orders).toMatchObject([{ id: 1, limit_price: requests[0].limit_price, version: first.version + 1, filled_quantity: 9 }]);
    expect(final.fills).toHaveLength(3);
});
