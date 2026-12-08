<?php
declare(strict_types=1);
// Included only by the existing authenticated API front controller.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function mcpReply(mixed $id, mixed $result): never
{
    echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'result'=>$result], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function mcpError(mixed $id, int $code, string $message, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]], JSON_UNESCAPED_UNICODE);
    exit;
}

function mcpDefinitions(): array
{
    $id = ['type'=>'integer','minimum'=>1];
    $fields = [
        'category_id'=>$id, 'title'=>['type'=>'string','minLength'=>1,'maxLength'=>180],
        'body'=>['type'=>'string','minLength'=>1,'maxLength'=>12000],
        'media_kind'=>['type'=>'string','enum'=>['none','image','video','link']],
        'media_url'=>['type'=>'string','maxLength'=>2048,'description'=>'图片、视频或链接必须使用 HTTPS 地址。'],
    ];
    $make = static function(string $name, string $description, array $properties, array $required, bool $read, bool $destructive = false): array {
        return [
            'name'=>$name,'description'=>$description,
            'inputSchema'=>['type'=>'object','properties'=>$properties ?: (object)[],
                'required'=>$required,'additionalProperties'=>false],
            'annotations'=>['readOnlyHint'=>$read,'destructiveHint'=>$destructive,
                'idempotentHint'=>$read,'openWorldHint'=>false],
        ];
    };
    return [
        $make('list_categories','查询 ns.315credit.org 的内容栏目。',[],[],true),
        $make('list_articles','按标题关键词、栏目和状态查询文章摘要，包括编号、版本和审核状态。',
            ['query'=>['type'=>'string','maxLength'=>180],
             'category_id'=>$id,
             'state'=>['type'=>'string','enum'=>['draft','pending','published','rejected']],
             'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>50]],[],true),
        $make('get_article','读取指定文章的完整内容和最新版本。修改或提交前先读取。',['id'=>$id],['id'],true),
        $make('create_draft','创建文章草稿。不会公开发布。',$fields,['category_id','title','body'],false),
        $make('update_draft','按最新版本修改完整草稿。已发布文章须先由后台撤回；版本冲突时重新读取。',
            ['id'=>$id,'version'=>$id]+$fields,['id','version','category_id','title','body'],false,true),
        $make('submit_for_review','提交指定版本的草稿给后台审核。不会直接发布。',
            ['id'=>$id,'version'=>$id],['id','version'],false),
    ];
}

function mcpArguments(string $name, array $args): array
{
    $definition = null;
    foreach (mcpDefinitions() as $candidate) {
        if ($candidate['name'] === $name) { $definition = $candidate; break; }
    }
    if (!$definition) { throw new DomainException('未知工具。',404); }
    $properties = (array)$definition['inputSchema']['properties'];
    if (array_diff(array_keys($args),array_keys($properties))) {
        throw new DomainException('请求包含不支持的字段。',422);
    }
    foreach ($definition['inputSchema']['required'] as $field) {
        if (!array_key_exists($field,$args)) { throw new DomainException('缺少字段：'.$field,422); }
    }
    foreach ($args as $field=>$value) {
        $rule = $properties[$field];
        if (($rule['type']==='integer' && (!is_int($value) || $value < $rule['minimum'] || $value > ($rule['maximum'] ?? PHP_INT_MAX)))
            || ($rule['type']==='string' && !is_string($value))) {
            throw new DomainException('字段格式无效：'.$field,422);
        }
        if ($rule['type']==='string' && isset($rule['maxLength'])
            && preg_match('/^.{'.($rule['minLength'] ?? 0).','.$rule['maxLength'].'}$/suD',$value)!==1) {
            throw new DomainException('字段长度无效：'.$field,422);
        }
        if (isset($rule['enum']) && !in_array($value,$rule['enum'],true)) {
            throw new DomainException('字段选项无效：'.$field,422);
        }
    }
    return $args;
}

function mcpExecute(string $name, array $args): array
{
    $args = mcpArguments($name,$args);
    if ($name==='list_categories') { return ['categories'=>categories()]; }
    if ($name==='get_article') { return ['article'=>article(positiveId($args['id']))]; }
    if ($name==='list_articles') {
        $where=[]; $parameters=[];
        if (isset($args['query'])) {
            $term=textField($args,'query',180,false);
            if ($term!=='') {
                // LOCATE treats %, _ and backslashes as literal characters.
                $where[]='LOCATE(?,title)>0'; $parameters[]=$term;
            }
        }
        if (isset($args['category_id'])) { $where[]='category_id=?'; $parameters[]=$args['category_id']; }
        if (isset($args['state'])) { $where[]='state=?'; $parameters[]=$args['state']; }
        $sql='SELECT id,category_id,title,state,is_demo,version,updated_at FROM articles';
        if ($where) { $sql.=' WHERE '.implode(' AND ',$where); }
        $sql.=' ORDER BY id DESC LIMIT '.($args['limit'] ?? 20);
        return ['articles'=>query($sql,$parameters)->fetchAll(PDO::FETCH_ASSOC)];
    }
    if ($name==='create_draft') { return ['article'=>changeArticle($args,'save','chatgpt')]; }
    if ($name==='update_draft') {
        return ['article'=>changeArticle($args,'save','chatgpt',positiveId($args['id']))];
    }
    if ($name==='submit_for_review') {
        return ['article'=>changeArticle($args,'submit','chatgpt',positiveId($args['id']))];
    }
    throw new DomainException('未知工具。',404);
}

$requestId=null;
try {
    $origin=$_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin!==null && !in_array($origin,[
        'https://ns.315credit.org','https://chatgpt.com','https://chat.openai.com'
    ],true)) { mcpError(null,-32600,'Origin 不受允许。',403); }
    $hash=getenv('FITNESS_API_TOKEN_SHA256');
    $authorization=$_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!$hash || !preg_match('/^Bearer ([A-Za-z0-9_-]{32,128})$/D',$authorization,$match)
        || !hash_equals($hash,hash('sha256',$match[1]))) {
        header('WWW-Authenticate: Bearer');
        mcpError(null,-32001,'需要有效授权。',401);
    }
    if ($_SERVER['REQUEST_METHOD']!=='POST') {
        header('Allow: POST');
        mcpError(null,-32600,'本连接使用 POST JSON 消息，不提供 SSE 订阅。',405);
    }
    $type=strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type!=='application/json') { mcpError(null,-32600,'请使用 application/json。',415); }
    $protocols=['2025-11-25','2025-06-18','2025-03-26'];
    $headerVersion=$_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
    if ($headerVersion!==null && !in_array($headerVersion,$protocols,true)) {
        mcpError(null,-32600,'不支持的协议版本。',400);
    }
    $raw=file_get_contents('php://input',false,null,0,65537);
    if (strlen($raw)>65536) { mcpError(null,-32600,'请求过大。',413); }
    $message=json_decode($raw,false,20,JSON_THROW_ON_ERROR);
    if (!$message instanceof stdClass || ($message->jsonrpc ?? '')!=='2.0' || !is_string($message->method ?? null)) {
        mcpError(null,-32600,'无效的 JSON-RPC 消息。',400);
    }
    $requestId=$message->id ?? null;
    $hasId=property_exists($message,'id');
    if ($hasId && !is_int($requestId) && !is_string($requestId) && $requestId!==null) {
        mcpError(null,-32600,'请求编号无效。',400);
    }
    if (!$hasId) {
        // Notifications never execute a business operation.
        if (!str_starts_with($message->method,'notifications/')) { mcpError(null,-32600,'请求必须包含编号。',400); }
        http_response_code(202); exit;
    }
    $params=$message->params ?? new stdClass();
    if (!$params instanceof stdClass) { mcpError($requestId,-32602,'参数必须为对象。'); }
    if ($message->method==='initialize') {
        $requested=$params->protocolVersion ?? '';
        $version=in_array($requested,$protocols,true) ? $requested : $protocols[0];
        mcpReply($requestId,[
            'protocolVersion'=>$version,'capabilities'=>['tools'=>['listChanged'=>false]],
            'serverInfo'=>['name'=>'ns-fitness-content','version'=>'1.0.0','title'=>'全民健身网站内容助手'],
            'instructions'=>'仅管理本站内容草稿及提交审核。不得声称已经发布；正式发布由后台审核员完成。',
        ]);
    }
    if ($message->method==='ping') { mcpReply($requestId,(object)[]); }
    if ($message->method==='tools/list') { mcpReply($requestId,['tools'=>mcpDefinitions()]); }
    if ($message->method!=='tools/call') { mcpError($requestId,-32601,'不支持的方法。'); }
    if (!is_string($params->name ?? null)) { mcpError($requestId,-32602,'缺少工具名称。'); }
    $arguments=$params->arguments ?? new stdClass();
    if (!$arguments instanceof stdClass) { mcpError($requestId,-32602,'工具参数必须为对象。'); }
    try {
        $result=mcpExecute($params->name,(array)$arguments);
        mcpReply($requestId,[
            'content'=>[['type'=>'text','text'=>json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]],
            'structuredContent'=>$result,'isError'=>false,
        ]);
    } catch (DomainException $error) {
        $result=['error'=>$error->getMessage(),'code'=>$error->getCode()];
        mcpReply($requestId,[
            'content'=>[['type'=>'text','text'=>json_encode($result,JSON_UNESCAPED_UNICODE)]],
            'structuredContent'=>$result,'isError'=>true,
        ]);
    }
} catch (JsonException $error) {
    mcpError($requestId,-32700,'JSON 格式无效。',400);
} catch (Throwable $error) {
    error_log('Fitness MCP: '.get_class($error));
    mcpError($requestId,-32603,'服务暂时不可用。');
}
