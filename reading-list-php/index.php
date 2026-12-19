<?php
// ============================================================
// 設定回應格式為 JSON，告訴前端回傳的資料是 JSON 格式
// ============================================================
ini_set("display_errors", "0");
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");
set_exception_handler(static function (Throwable $e): void {
    http_response_code(500);
    echo json_encode(["error" => "伺服器暫時無法完成操作"]);
});

function loadDotEnv(string $path): void
{
    if (!file_exists($path)) return;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if (str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key, " \t\r\n\0\x0B\xEF\xBB\xBF"); // 去掉 BOM
        $val = trim($val);
        // 優先使用部署環境中的設定，不由本機檔案覆寫。
        if (getenv($key) === false) {
            putenv("$key=$val");
            $_ENV[$key] = $val;
        }
    }
}
loadDotEnv(__DIR__ . '/.env');

// 僅允許此 API 的路徑，避免直接請求設定檔、原始碼或其他檔案。
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (!is_string($path) || !preg_match('#^/api/books(?:/[0-9]+)?$#D', $path)) {
    http_response_code(404);
    echo json_encode(["error" => "Not found"]);
    exit;
}

// CORS 僅允許明確指定的前端來源（開發環境預設 localhost）。
$allowedOrigins = array_filter(array_map('trim', explode(',', getenv('ALLOWED_ORIGINS') ?: 'http://localhost:5173,http://127.0.0.1:5173')));
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    if (!in_array($origin, $allowedOrigins, true)) {
        http_response_code(403);
        echo json_encode(["error" => "Origin not allowed"]);
        exit;
    }
    header("Access-Control-Allow-Origin: " . $origin);
    header("Vary: Origin");
}
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 單一使用者工具：未設定有效金鑰便拒絕存取，不退回匿名模式。
// 對外部署必須使用 HTTPS，並將金鑰只保存在伺服器環境與使用者記憶體。
$apiToken = getenv('API_ACCESS_TOKEN');
if (!is_string($apiToken) || strlen($apiToken) < 32) {
    http_response_code(503);
    echo json_encode(["error" => "API 尚未完成安全設定"]);
    exit;
}
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer ([^\s]+)$/iD', $authorization, $match) || !hash_equals($apiToken, $match[1])) {
    http_response_code(401);
    echo json_encode(["error" => "需要有效的 API 存取金鑰"]);
    exit;
}

// ============================================================
// 取得當前請求的 HTTP 方法（GET / POST / PUT / DELETE）
// ============================================================
$method = $_SERVER["REQUEST_METHOD"];

// ============================================================
// 引入 BookController，載入所有書籍相關的函式
// __DIR__ 代表當前檔案所在目錄，確保路徑不會因執行位置不同而出錯
// ============================================================
require_once __DIR__ . "/src/controllers/BookController.php";

// ============================================================
// 取得請求的 URL 路徑（去掉 query string）
// 例如 /api/books?id=1 → 只取 /api/books
// ============================================================
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);

// ============================================================
// 路由判斷：根據 HTTP method 和路徑，決定呼叫哪個 controller 函式
// ============================================================

// GET /api/books → 取得所有書籍
if ($method === "GET" && $path === "/api/books") {
    getAll();
}

// GET /api/books/{id} → 取得單筆書籍
// preg_match 用正則從路徑中抓出動態的 id
// \d+ 代表一個或多個數字，() 將抓到的值存入 $matches[1]
if ($method === "GET" && preg_match("/\/api\/books\/(\d+)/", $path, $matches)) {
    $id = $matches[1];
    getById($id);
}

// POST /api/books → 新增書籍
if ($method === "POST" && $path === "/api/books") {
    create();
}

// PUT /api/books/{id} → 更新指定書籍
if ($method === "PUT" && preg_match("/\/api\/books\/(\d+)/", $path, $matches)) {
    $id = $matches[1];
    update($id);
}

// DELETE /api/books/{id} → 刪除指定書籍
if ($method === "DELETE" && preg_match("/\/api\/books\/(\d+)/", $path, $matches)) {
    $id = $matches[1];
    delete($id);
}
