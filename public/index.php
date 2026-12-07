<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/coaches.php';

header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; media-src 'self' https:; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$templates = ['index', 'events', 'venues', 'guidance', 'coaches', 'ranking', 'signup'];
$page = $path === '/' ? 'index' : substr((string)$path, 1, -5);
if (!in_array($page, $templates, true) || ($path !== '/' && $path !== "/$page.html")) {
    http_response_code(404);
    exit('页面不存在');
}
$html = file_get_contents(dirname(__DIR__) . "/legacy/$page.html");
$document = new DOMDocument();
$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
$settings = settings();

function replaceText(DOMNode $node, string $value): void
{
    while ($node->firstChild) {
        $node->removeChild($node->firstChild);
    }
    $node->appendChild($node->ownerDocument->createTextNode($value));
}

foreach ([
    'site_title' => '//title|//header//h1|//footer//h4',
    'tagline' => '//div[@class="topbar"]/div',
    'hero_title' => '//section[@class="hero"]//h2',
    'hero_intro' => '//section[@class="hero"]//p',
    'footer' => '//footer//p',
] as $key => $selector) {
    if (($settings[$key] ?? '') !== '') {
        foreach ($xpath->query($selector) as $node) {
            replaceText($node, $settings[$key]);
        }
    }
}

foreach ($xpath->query('//a[@href="admin/index.html"]') as $anchor) {
    $anchor->setAttribute('href', '/admin/index.php');
}
foreach ([
    'home'=>'index.html', 'events'=>'events.html', 'venues'=>'venues.html',
    'guidance'=>'guidance.html','coaches'=>'coaches.html','ranking'=>'ranking.html',
    'signup'=>'signup.html','admin'=>'/admin/index.php',
] as $key => $href) {
    if (($settings['nav_' . $key] ?? '') !== '') {
        foreach ($xpath->query('//nav/a[@href="' . $href . '"]') as $anchor) {
            replaceText($anchor, $settings['nav_' . $key]);
        }
    }
}
foreach ($xpath->query('//img') as $image) {
    $source = $image->getAttribute('src');
    if (parse_url($source, PHP_URL_HOST) === 'images.unsplash.com') {
        $image->setAttribute('src', '/assets/' . basename(parse_url($source, PHP_URL_PATH)) . '.jpg');
    }
}
foreach ($xpath->query('//script') as $script) {
    $script->parentNode->removeChild($script);
}
foreach ($xpath->query('//*[@onclick or @onsubmit]') as $element) {
    $element->removeAttribute('onclick');
    $element->removeAttribute('onsubmit');
    if (in_array($element->nodeName, ['button','input'], true)) {
        $element->setAttribute('disabled', 'disabled');
    }
}
foreach ($xpath->query('//form') as $form) {
    $form->parentNode->removeChild($form);
}
$body = $xpath->query('//body')->item(0);
$notice = $document->createElement('p', '原站演示内容 · 现有统计、活动、场馆和积分样例均未核验。实际开放时段以业务申请页为准。');
$notice->setAttribute('class', $page === 'index' ? 'container' : 'container section');
$notice->setAttribute('role', 'note');
$header = $xpath->query('//header')->item(0);
$originalFooter = $xpath->query('//footer')->item(0);
if ($page === 'index' && $originalFooter) {
    $body->insertBefore($notice, $originalFooter);
} else {
    $body->insertBefore($notice, $header->nextSibling);
}
foreach (['party'=>'党建与全民健身','university'=>'高校 AI 体育'] as $slug => $label) {
    $nav = $notice;
    if ($nav) {
        $link = $document->createElement('a', $label);
        $link->setAttribute('href', '/programs.php?channel=' . $slug);
        $nav->appendChild($document->createTextNode(' · '));
        $nav->appendChild($link);
    }
}

if (in_array($page, ['events', 'venues', 'signup'], true)) {
    $serviceLink = $document->createElement('a', $page === 'venues' ? '查看开放时段并预约' : '查看开放赛事并报名');
    $serviceLink->setAttribute('class', 'btn');
    $serviceLink->setAttribute('href', '/service.php?kind=' . ($page === 'venues' ? 'venue' : 'event'));
    $notice->appendChild($document->createElement('br'));
    $notice->appendChild($serviceLink);
}
$footer = $xpath->query('//footer')->item(0);
if ($footer && ($settings['icp'] ?? '') !== '') {
    $line = $document->createElement('p');
    replaceText($line, $settings['icp']);
    ($xpath->query('//footer/div')->item(0) ?? $footer)->appendChild($line);
}
if (in_array($page, ['coaches', 'ranking'], true)) {
    $ranking = $page === 'ranking';
    $registry = $document->createElement('section');
    $registry->setAttribute('class', 'container section');
    $registry->appendChild($document->createElement('h3', $ranking ? '已核验指导员积分排行' : '已核验指导员名录'));
    if (!$ranking) {
        $entry = $document->createElement('a', '指导员接单');
        $entry->setAttribute('href', '/assignment.php');
        $registry->appendChild($entry);
    }
    $records = publicCoaches($ranking);
    if (!$records) {
        $registry->appendChild($document->createElement('p', '暂无已核验记录。'));
    }
    $list = $document->createElement($ranking ? 'ol' : 'ul');
    foreach ($records as $record) {
        $item = $document->createElement('li');
        $detail = $ranking ? $record['total'] . ' 分' : $record['specialty'];
        replaceText($item, $record['public_name'] . ' · ' . $record['district'] . ' · ' . $detail);
        $list->appendChild($item);
    }
    if ($records) {
        $registry->appendChild($list);
    }
    $body->insertBefore($registry, $notice->nextSibling);
}
if ($page === 'index') {
    $feed = $document->createElement('section');
    $feed->setAttribute('class', 'container section');
    $feed->appendChild($document->createElement('h3', '平台发布'));
    $articles = query("SELECT a.*, c.label FROM articles a JOIN categories c ON c.id=a.category_id WHERE a.state='published' ORDER BY a.updated_at DESC, a.id DESC LIMIT 30");
    foreach ($articles as $row) {
        $card = $document->createElement('article');
        $card->setAttribute('class', 'card card-body');
        foreach (['small' => $row['label'] . ($row['is_demo'] ? ' · 演示数据（未核验）' : ''), 'h4' => $row['title'], 'p' => $row['body']] as $tag => $value) {
            $line = $document->createElement($tag);
            replaceText($line, $value);
            $card->appendChild($line);
        }
        if ($row['media_kind'] === 'image') {
            $media = $document->createElement('img');
            $media->setAttribute('src', $row['media_url']);
            $media->setAttribute('alt', $row['title']);
            $card->appendChild($media);
        } elseif ($row['media_kind'] === 'video') {
            $media = $document->createElement('video');
            $media->setAttribute('src', $row['media_url']);
            $media->setAttribute('controls', 'controls');
            $media->setAttribute('preload', 'none');
            $card->appendChild($media);
        } elseif ($row['media_kind'] === 'link') {
            $media = $document->createElement('a', '访问相关网页');
            $media->setAttribute('href', $row['media_url']);
            $card->appendChild($media);
        }
        $feed->appendChild($card);
    }
    if ($feed->childNodes->length > 1) {
        $body->insertBefore($feed, $footer);
    }
}
foreach ($document->childNodes as $node) {
    if ($node->nodeType === XML_PI_NODE) {
        $document->removeChild($node);
        break;
    }
}
header('Content-Type: text/html; charset=UTF-8');
echo $document->saveHTML();
