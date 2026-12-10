# 台指期貨模擬交易台

使用同一個模擬帳戶在桌面或手機瀏覽器交易臺股期貨（大台 TX）。選擇到期月份後可查看日夜盤、模擬成交價及五檔，並查詢保存在 SQLite 的委託、成交和多空持倉。

## 本機啟動

需要 PHP 8.4.1 以上（含 PDO SQLite、Mbstring 和 XML 擴充套件）、Composer，以及 Node.js 20.19+ 或 22.12+。

Ubuntu 的系統套件、首次初始化與驗證步驟見 [Laravel 本機環境安裝紀錄](docs/laravel-setup.md)。

```bash
composer install
npm ci
cp -n .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan paper:account trader@example.com --name="模擬交易者"
npm run build
php artisan paper:replay day-open
php artisan serve
```

首次設定時執行 `key:generate`，並在建立帳戶時依提示輸入兩次密碼。接著開啟 [本機交易台](http://127.0.0.1:8000)。

若要從同一區網的手機登入，請用 `php artisan serve --host=0.0.0.0` 啟動，再以手機瀏覽器開啟電腦的區網 IP 和連接埠 8000。兩個裝置使用同一帳號，各自維持登入狀態。

在另一個終端執行 `php artisan paper:replay` 可推進到下一個行情事件。模擬時間會隨重播進度前進。各盤別、行情中斷與恢復的步驟見 [模擬行情重播](docs/market-replay.md)。

## 匯入期交所歷史 K 線

以 PHP Zip 擴充套件讀取含 `1m.csv`、`5m.csv`、`10m.csv`、`30m.csv`、`1h.csv`、`4h.csv`、`1d.csv`、`1w.csv` 的歷史 K 線 ZIP。

```bash
php artisan migrate
php artisan paper:import-taifex path/to/candles.zip
```

匯入器會先登錄 [`taifex-history-contracts.php`](database/fixtures/taifex-history-contracts.php) 的歷史契約，目前包含 `TX-2026-11`（臺灣時間 2026-11-18 13:30 到期）。將含前月合約的同格式 ZIP 路徑代入上方指令即可匯入，也可以分次匯入不同月份。同一契約、週期和時間的 K 棒可重複匯入更新，未登錄的契約會使整份 ZIP 匯入失敗。

期交所提供最近 30 個交易日的逐筆成交資料，下載範圍會隨交易日往後移。請及早下載所需日期並保存整理好的 K 線 ZIP。 [期交所逐筆成交資料下載](https://www.taifex.com.tw/cht/3/dlFutPrevious30DaysSalesData)

選擇已匯入的契約月份後，圖表預設顯示「期交所歷史」。近月合約有前月資料時會顯示「近月連續」，以前月到期交易日為界串接。已到期的月份可從契約選單單獨查看。可交易的月份可切換到「模擬重播」使用圖上委託操作。匯入資料保存在 SQLite 的 `paper_taifex_candles` 表。

## 測試

```bash
composer test
npm run build
npx playwright install chromium
npm run test:e2e
```

瀏覽器測試會為每個案例建立暫存 SQLite 資料庫及獨立本機伺服器。驗收步驟和結果見 [交易台驗收](docs/acceptance.md)。
