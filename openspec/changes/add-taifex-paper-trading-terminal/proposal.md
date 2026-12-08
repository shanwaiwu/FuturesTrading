# Proposal

## Why

使用者希望用電腦或手機瀏覽器手動交易台指期貨，操作像 MT5 一樣直接。先以模擬帳戶驗證從看報價到查成交的流程，即可在確認元大期貨 API 權限與測試方式期間驗收交易介面。

## What Changes

- 建立繁體中文交易台，採用 Vue 與 Tailwind CSS。桌面同時顯示行情、下單、委託和持倉，手機由固定買賣入口展開確認單。
- 第一版以單人、單一模擬帳戶和臺股期貨（大台 TX）的月到期契約為範圍。可選合約月份、看模擬五檔與盤別，並在行情中斷時看到最後更新時間。
- 提供市價及限價手動買賣，支援新倉、平倉、撤銷未成交口數、查詢委託與成交、檢視持倉。Laravel 儲存委託、成交和持倉，供不同裝置查閱。
- 首版以模擬行情和成交回報驗收。元大實盤接線、真實即時與歷史行情、小台／微台、條件單和自動交易留待後續變更。

## Capabilities

### New Capabilities

- `taifex-paper-market` 管理可選契約、模擬五檔、日夜盤、行情新鮮度與交易日。
- `taifex-paper-trading` 提供跨裝置的手動委託、確認、撤單、成交與持倉查詢。

### Modified Capabilities

## Impact

- 工作區將新增 Vue 與 Tailwind CSS 交易介面、Laravel 應用、模擬行情與執行服務、資料庫及測試資料。
- 後續實盤變更優先驗證元大證券 SPARK API 的期貨帳戶權限、測試方式、行情和委託代碼，以及回報和查單行為。 [元大證券 SPARK API](https://www.yuanta.com.tw/file-repository/content/API/page/index.html)
