<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

if (($_GET['resource'] ?? null) === 'mcp') {
    require dirname(__DIR__) . '/mcp.php';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $tokenHash = getenv('FITNESS_API_TOKEN_SHA256');
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!$tokenHash || !preg_match('/^Bearer ([A-Za-z0-9_-]{32,128})$/D', $authorization, $matches)
        || !hash_equals($tokenHash, hash('sha256', $matches[1]))) {
        header('WWW-Authenticate: Bearer');
        throw new DomainException('需要有效授权。', 401);
    }
    $resource = $_GET['resource'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? positiveId($_GET['id']) : null;
    if ($method === 'GET' && $resource === 'categories') {
        $result = categories();
    } elseif ($method === 'GET' && $resource === 'articles' && $id !== null) {
        $result = article($id);
    } elseif (in_array($method, ['POST', 'PATCH'], true) && $resource === 'articles') {
        if ($method === 'PATCH' && $id === null) {
            throw new DomainException('修改必须指定内容编号。', 422);
        }
        $raw = file_get_contents('php://input', false, null, 0, 65537);
        if (strlen($raw) > 65536) {
            throw new DomainException('请求过大。', 413);
        }
        $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_is_list($input)) {
            throw new DomainException('请求必须为 JSON 对象。', 422);
        }
        $action = $input['action'] ?? 'save';
        if (!in_array($action, ['save', 'submit'], true)) {
            throw new DomainException('此授权仅能保存草稿和提交审核。', 403);
        }
        if ($id === null && $action !== 'save') {
            throw new DomainException('请先创建内容。', 422);
        }
        $result = changeArticle($input, $action, 'chatgpt', $id);
        if ($id === null) {
            http_response_code(201);
        }
    } else {
        throw new DomainException('接口不存在。', 404);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (DomainException | JsonException $error) {
    http_response_code($error instanceof JsonException ? 400 : $error->getCode());
    echo json_encode(['error' => $error instanceof JsonException ? 'JSON 格式无效。' : $error->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('Fitness API: ' . get_class($error));
    http_response_code(500);
    echo '{"error":"服务暂时不可用"}';
}
