# Laravel 本機環境安裝紀錄

2026-12-09 在 Ubuntu 26.04.1 LTS 安裝並驗證台指期貨模擬交易台。專案鎖定 Laravel 13.46.0，PHP 版本需符合 `composer.json` 的 `^8.4.1`，資料庫使用 SQLite。

| 工具 | 本機版本 |
| --- | --- |
| PHP CLI | 8.5.4（Ubuntu 套件 `8.5.4-0ubuntu1.8`） |
| Composer | 2.9.5 |
| Node.js | 22.22.1 |
| npm | 9.2.0 |

## 安裝 Ubuntu 套件

```bash
sudo apt-get update
sudo apt-get install --no-install-recommends \
  php-cli php-sqlite3 php-mbstring php-xml php-curl php-zip composer unzip
```

`php-sqlite3` 提供 PDO SQLite 驅動。`php-mbstring` 和 `php-xml` 提供應用程式及 PHPUnit 使用的擴充套件。

本機沿用已安裝的 Node.js 與 npm。在尚未安裝的 Ubuntu 26.04 上，可執行 `sudo apt-get install nodejs npm`。Vite 8 需要 Node.js 20.19+ 或 22.12+。 [Vite 8 版本說明](https://vite.dev/blog/announcing-vite8)

```bash
php -v
composer --version
node --version
npm --version
```

## 初始化專案

從專案根目錄執行。首次建立 `.env` 和 SQLite 檔案時，以下指令只開放目前使用者讀寫。已存在的檔案會繼續沿用。

```bash
if [ ! -e .env ]; then
  (umask 077 && cp .env.example .env)
fi
if [ ! -e database/database.sqlite ]; then
  (umask 077 && touch database/database.sqlite)
fi

composer install --no-interaction --no-progress
npm ci --no-audit --no-fund

if grep -qx 'APP_KEY=' .env; then
  php artisan key:generate --no-interaction
fi
php artisan migrate --no-interaction
npm run build
```

新資料庫可執行 `php artisan paper:replay day-open` 載入日盤開盤行情。用 `php artisan paper:replay --status` 查看目前進度。 [模擬行情重播](market-replay.md)

## 啟動與登入

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

開啟 [交易台登入頁](http://127.0.0.1:8000/login)。首次登入前，在另一個終端的專案根目錄執行下列指令，填入自己的電子郵件和名稱，依提示輸入兩次密碼。密碼至少 12 字元且最多 72 位元組。本次安裝已初始化行情，模擬帳戶由使用者自行建立。

```bash
php artisan paper:account trader@example.com --name="模擬交易者"
```

## 驗證結果

```bash
composer check-platform-reqs
php artisan migrate:status
composer test
```

開發伺服器啟動後，在另一個終端檢查 HTTP 回應。

```bash
curl -fsS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/up
curl -fsS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/login
```

- Composer 平台需求全部通過，Artisan 回報 Laravel 13.46.0。
- 3 筆 SQLite 遷移已執行，行情停在 `day-open`。
- Vite 8.4.2 完成前端建置，產生 `public/build/manifest.json`。
- PHPUnit 通過 19 項測試及 261 個斷言。
- `/up` 與 `/login` 均回傳 HTTP 200。未登入時，`/` 回傳 HTTP 302 並導向 `/login`。
