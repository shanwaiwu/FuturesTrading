# 模擬行情重播

完成專案安裝、SQLite 遷移和帳戶建立後，在新資料庫載入模擬日曆及成交歷史，再啟動交易台。

```bash
php artisan paper:replay waiting
php artisan serve
```

開啟 `http://127.0.0.1:8000` 並登入。若以 Vite 開發，請在另一個終端執行 `npm run dev`。若使用建置後的靜態檔案，請先執行 `npm run build`。

在 `waiting`，兩個契約都可查看至少四個交易週的成交歷史，五檔仍顯示等待首筆報價。可直接執行 `php artisan paper:replay day-open` 同時載入歷史並發布 2026-12 首筆五檔。

若 SQLite 已有重播進度，先執行遷移，再於同一資料庫補入歷史。

```bash
php artisan migrate
php artisan paper:replay --status
php artisan paper:replay --backfill
php artisan paper:replay --status
```

補入後，兩次查到的步驟與模擬時間相同。補入程序會載入日曆和歷史，並加入截至原步驟的市場成交。可重複執行，保留五檔、掛單、成交及持倉。

在與交易台相同的應用程式目錄中執行重播指令。省略步驟名稱會執行下一步，也可指定較晚的步驟，依序套用中間的行情與日曆事件。指定目前的步驟只顯示進度。瀏覽器會在下一次定期查詢時顯示更新。

```bash
php artisan paper:replay day-open
php artisan paper:replay day-trade-only
php artisan paper:replay day-disconnected
php artisan paper:replay night-after-midnight
php artisan paper:replay expiry
php artisan paper:replay holiday
```

在 `day-open`，以 22,001 限價買進 2026-12 的 2 口新倉，成交 1 口並留下 1 口掛單。再推進到 `day-trade-only`，1 分 K 的 09:00 這根收在 21,995，五檔時間仍為 09:00:00，委託仍餘 1 口。此時另一筆市價買進 1 口會在 22,002 成交。

在 `day-disconnected`，歷史 K 線仍可瀏覽。在 `night-after-midnight`，2027-01 的 23:00 四小時 K 涵蓋午夜前後的成交，開在 22,114、收在 22,115。日線將這兩筆歸到 12 月 16 日。在 `expiry`，2026-12 於 13:30 到期，交易台仍可切到 2027-01。在 `holiday`，目前行情顯示休市，可繼續向左瀏覽歷史 K 線。

| 步驟 | 臺灣時間 | 驗收資料 |
| --- | --- | --- |
| `waiting` | 2026-12-15 08:45:00 | 日盤開市。兩個月份都在等首筆報價。 |
| `day-open` | 2026-12-15 09:00:00 | 2026-12 首筆五檔，最佳賣價 22,001，1 口。 |
| `day-next-month` | 2026-12-15 09:00:03 | 2027-01 首筆五檔，最近成交價 22,100。09:00 區間可用於驗證只有帳戶成交標記的情況。 |
| `day-trade-only` | 2026-12-15 09:00:06 | 2026-12 新增 21,995 的模擬市場成交，原五檔與掛單仍有效。 |
| `day-stale` | 2026-12-15 09:00:30 | 使用預設 15 秒門檻時，兩個月的行情均已過期。 |
| `day-disconnected` | 2026-12-15 09:00:35 | 兩個月份斷線，保留最後五檔與時間。 |
| `day-recovered` | 2026-12-15 09:00:40 | 2026-12 收到新的五檔，2027-01 仍斷線。 |
| `day-close` | 2026-12-15 13:45:00 | 日盤結束，顯示休市。 |
| `night-open` | 2026-12-15 23:59:55 | 交易日為 2026-12-16。2026-12 最佳賣價 22,015，1 口。 |
| `night-after-midnight` | 2026-12-16 00:00:03 | 維持同一夜盤及交易日。2026-12 在 22,015 再有 1 口。 |
| `expiry-day` | 2026-12-16 13:29:55 | 2026-12 到期前最後一筆快照。 |
| `expiry` | 2026-12-16 13:30:00 | 2026-12 停止交易，日盤繼續，仍可選 2027-01。 |
| `closed` | 2026-12-16 13:45:00 | 日盤結束，顯示休市。 |
| `holiday` | 2026-12-17 10:00:00 | 模擬日曆未安排盤別，顯示休市。 |

每一步會固定伺服器使用的模擬時間，直到下一個事件。SQLite 保留重播進度，重啟後可從原步驟繼續。若要重跑較早的場景，請用 `DB_DATABASE` 指定另一個空白 SQLite 檔案，並用同一設定遷移、建立帳戶、執行重播和啟動伺服器。

可用 `PAPER_QUOTE_FRESHNESS_SECONDS` 調整行情新鮮度。各盤起訖、交易日期與契約最後可交易時刻取自模擬日曆。歷史成交為驗收用固定資料，夜盤依下一個交易日歸屬，包含週五夜盤歸入次週的案例。 [模擬日曆](../database/fixtures/paper-market.php) · [成交歷史](../database/fixtures/paper-market-history.php)
