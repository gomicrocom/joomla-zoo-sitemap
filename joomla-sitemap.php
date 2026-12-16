<?php
/**
 * Joomla / ZOO Sitemap Generator 0.1.0
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Installation: Joomla root/cli/joomla-sitemap.php
 * Run as the website account, not as root.
 */
declare(strict_types=1);

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\User\User;
use Joomla\CMS\Language\Language;
use Joomla\Database\DatabaseInterface;
use Joomla\Session\SessionInterface;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

$args = array_slice($argv, 1);
if (in_array('--help', $args, true)) {
    echo "joomla-sitemap.php --dry-run [--check-http] [--verbose]\njoomla-sitemap.php --publish --check-http [--verbose]\n";
    exit(0);
}
if (array_diff($args, ['--dry-run', '--verbose', '--check-http', '--publish'])
    || (in_array('--publish', $args, true) && (!in_array('--check-http', $args, true) || in_array('--dry-run', $args, true)))) {
    fwrite(STDERR, "Invalid arguments. --publish requires --check-http. See --help.\n");
    exit(2);
}
$verbose = in_array('--verbose', $args, true);
$publish = in_array('--publish', $args, true);
$checkHttp = in_array('--check-http', $args, true);
$root = dirname(__DIR__);
if (!is_file($root . '/includes/framework.php')) {
    fwrite(STDERR, "Joomla not found. Place this script in the Joomla cli/ directory.\n");
    exit(2);
}

// Site-specific settings are stored outside the publicly served Joomla directory.
$configPath = dirname($root) . '/sitemap-config.php';
try {
    if (!is_readable($configPath)) {
        throw new RuntimeException('Configuration missing: ' . $configPath);
    }
    $config = require $configPath;
    if (!is_array($config)) {
        throw new RuntimeException('Configuration must return an array.');
    }
    $base = rtrim((string)($config['base_url'] ?? ''), '/');
    $origin = parse_url($base);
    if (!filter_var($base, FILTER_VALIDATE_URL) || !is_array($origin)
        || ($origin['scheme'] ?? '') !== 'https' || empty($origin['host'])
        || isset($origin['user']) || isset($origin['pass']) || isset($origin['port'])
        || isset($origin['query']) || isset($origin['fragment']) || !empty($origin['path'])) {
        throw new RuntimeException('base_url must be a root-level HTTPS origin without credentials, port, path or query.');
    }
    $types = $config['zoo_types'] ?? [];
    if (array_key_exists('zoo_types', $config) && $config['zoo_types'] === null) {
        $types = null;
    }
    if ($types !== null && (!is_array($types) || array_filter($types, static fn($v) => !is_string($v)))) {
        throw new RuntimeException('zoo_types must be an array of strings or null.');
    }
    define('BASE_URL', $base);
    define('SITE_HOST', strtolower($origin['host']));
    define('ZOO_ENABLED', ($config['zoo_enabled'] ?? false) === true);
    define('ZOO_ALL_TYPES', $types === null);
    define('ZOO_TYPES', $types ?? []);
    define('PREFERRED_MENU', (string)($config['preferred_menu'] ?? 'mainmenu'));
    define('HTTP_DELAY_US', max(100, min(5000, (int)($config['http_delay_ms'] ?? 150))) * 1000);
    define('SCHEMA_PATH', (string)($config['schema_path'] ?? dirname($root) . '/sitemap.xsd'));
} catch (Throwable $e) {
    fwrite(STDERR, 'Configuration error: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

// Set the site routing context without performing a web request.
$_SERVER['HTTP_HOST'] = SITE_HOST;
$_SERVER['SERVER_NAME'] = SITE_HOST;
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

function params(string $json): array {
    $value = json_decode($json, true);
    return is_array($value) ? $value : [];
}

function noindex(array $data): bool {
    foreach ($data as $key => $val) {
        if (is_array($val) && noindex($val)) {
            return true;
        }
        if (is_string($val) && preg_match('/(?:^|[._-])robots$/i', (string)$key)
            && preg_match('/\b(?:noindex|none)\b/i', $val)) {
            return true;
        }
    }
    return false;
}

function inWindow(array $row, string $now): bool {
    foreach (['publish_up', 'publish_down'] as $field) {
        $date = (string)($row[$field] ?? '');
        if ($date === '' || str_starts_with($date, '0000-00-00')) {
            continue;
        }
        if (($field === 'publish_up' && $date > $now)
            || ($field === 'publish_down' && $date < $now)) {
            return false;
        }
    }
    return true;
}

function keyed(array $rows): array {
    $result = [];
    foreach ($rows as $row) {
        $result[(int)$row['id']] = $row;
    }
    return $result;
}

function ancestorAllowed(int $id, array $tree, array $levels, bool $zoo): bool {
    $seen = [];
    while ($id > ($zoo ? 0 : 1)) {
        if (isset($seen[$id]) || !isset($tree[$id])) {
            return false;
        }
        $seen[$id] = true;
        $r = $tree[$id];
        if ((int)$r['published'] !== 1
            || (!$zoo && !in_array((int)$r['access'], $levels, true))) {
            return false;
        }
        $id = (int)$r[$zoo ? 'parent' : 'parent_id'];
    }
    return true;
}

/** Normalisiert und überprüft die Ausgabe des Joomla-Routers. */
function siteUrl(string $link): string {
    $url = html_entity_decode(Route::_($link, false, 0, true), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (str_starts_with($url, '/')) {
        $url = BASE_URL . $url;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
        || strtolower($parts['host'] ?? '') !== SITE_HOST
        || isset($parts['port'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || strlen($url) >= 2048) {
        throw new RuntimeException('Invalid or external router URL: ' . $url);
    }
    return $url;
}

function directMenu(array $menus, string $type, int $id): ?array {
    $found = [];
    foreach ($menus as $m) {
        if ($m['kind'] === $type && $m['target'] === $id) {
            $found[] = $m;
        }
    }
    if (!$found) {
        return null;
    }
    usort($found, static fn($a, $b) =>
        [-(int)$a['home'], $a['menutype'] === PREFERRED_MENU ? 0 : 1, (int)$a['id']]
        <=> [-(int)$b['home'], $b['menutype'] === PREFERRED_MENU ? 0 : 1, (int)$b['id']]);
    return $found[0];
}

/** Prüft die tatsächlich ausgelieferte Seite, ohne Weiterleitungen zu verfolgen. */
function inspectHttp(string $url): array {
    $body = '';
    $headers = [];
    $ch = curl_init($url);
    if ($ch === false) {
        return ['error', 'HTTP transport: cURL initialization failed'];
    }
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'joomla-zoo-sitemap/0.1.0 (local URL check)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            if (str_starts_with($line, 'HTTP/')) {
                $headers = [];
            } elseif (($pos = strpos($line, ':')) !== false) {
                $headers[strtolower(trim(substr($line, 0, $pos)))][] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$body): int {
            if (strlen($body) + strlen($data) > 8 * 1024 * 1024) {
                return 0;
            }
            $body .= $data;
            return strlen($data);
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($ok === false) {
        return ['error', 'HTTP transport: ' . $err];
    }
    if ($status !== 200) {
        $destination = implode(', ', $headers['location'] ?? []);
        return ['error', 'HTTP ' . $status . ($destination ? ' -> ' . $destination : '')];
    }
    if (!preg_match('~^(text/html|application/xhtml\+xml)(?:;|$)~i', $contentType)) {
        return ['error', 'Not HTML: ' . $contentType];
    }
    foreach ($headers['x-robots-tag'] ?? [] as $tag) {
        if (preg_match('/\b(noindex|none)\b/i', $tag)) {
            return ['noindex', 'X-Robots-Tag: ' . $tag];
        }
    }
    $html = new DOMDocument();
    if (!$html->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return ['error', 'Could not parse HTML'];
    }
    $xpath = new DOMXPath($html);
    $head = $xpath->query('//head')->item(0);
    if (!$head) {
        return ['error', 'HTML without head'];
    }
    foreach ($xpath->query('.//meta', $head) as $meta) {
        $name = strtolower(trim($meta->getAttribute('name')));
        if (in_array($name, ['robots', 'googlebot', 'bingbot'], true)
            && preg_match('/\b(noindex|none)\b/i', $meta->getAttribute('content'))) {
            return ['noindex', 'HTML-Meta: ' . $name . '=' . $meta->getAttribute('content')];
        }
        if (strtolower(trim($meta->getAttribute('http-equiv'))) === 'refresh') {
            return ['error', 'HTML-Meta-Refresh'];
        }
    }
    $canonicals = [];
    foreach ($xpath->query('.//link', $head) as $link) {
        if (preg_match('/(?:^|\s)canonical(?:\s|$)/i', $link->getAttribute('rel'))) {
            $href = trim($link->getAttribute('href'));
            if ($href === '') {
                return ['error', 'Empty canonical link'];
            }
            if (str_starts_with($href, '//')) {
                $href = 'https:' . $href;
            } elseif (str_starts_with($href, '/')) {
                $href = BASE_URL . $href;
            }
            $canonicals[] = $href;
        }
    }
    foreach ($headers['link'] ?? [] as $header) {
        if (preg_match_all('~<([^>]+)>\s*;[^,]*\brel\s*=\s*"?canonical"?~i', $header, $matches)) {
            foreach ($matches[1] as $href) {
                $canonicals[] = str_starts_with($href, '/') && !str_starts_with($href, '//') ? BASE_URL . $href : $href;
            }
        }
    }
    foreach (array_unique($canonicals) as $canonical) {
        if ($url !== $canonical) {
            return ['error', 'Canonical differs: ' . $canonical];
        }
    }
    return ['ok', $canonicals ? 'Canonical matches' : 'No canonical specified'];
}

try {
    if ($publish) {
        $lock = fopen(dirname($root) . '/.joomla-sitemap.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Publish already running or lock unavailable.');
        }
    }
    if ($checkHttp && !function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for --check-http.');
    }
    $schema = SCHEMA_PATH;
    if (!is_readable($schema)) {
        throw new RuntimeException('Official sitemap schema missing: ' . $schema);
    }
    define('_JEXEC', 1);
    define('JPATH_BASE', $root);
    require_once $root . '/includes/defines.php';
    require_once $root . '/includes/framework.php';

    $container = Factory::getContainer();
    $container->alias(SessionInterface::class, 'session.web.site')
        ->alias(\Joomla\CMS\Session\Session::class, 'session.web.site')
        ->alias('session', 'session.web.site')
        ->alias('JSession', 'session.web.site')
        ->alias('session.web', 'session.web.site');
    $app = $container->get(SiteApplication::class);
    Factory::$application = $app;
    $app->createExtensionNamespaceMap();
    $app->loadLanguage(Language::getInstance((string)$app->get('language', 'en-GB')));
    $guest = new User();
    $app->loadIdentity($guest);
    $levels = array_map('intval', $guest->getAuthorisedViewLevels());
    if (!$levels) {
        throw new RuntimeException('Could not determine guest access levels.');
    }
    // Joomla nutzt intern UTC für Veröffentlichungsdaten.
    $now = gmdate('Y-m-d H:i:s');
    $siteMenu = $app->getMenu('site');
    if ($siteMenu && ($home = $siteMenu->getDefault())) {
        $siteMenu->setActive($home->id);
    }

    $db = $container->get(DatabaseInterface::class);
    $rows = static function (string $sql) use ($db): array {
        $db->setQuery($sql);
        return $db->loadAssocList() ?: [];
    };
    $jCats = keyed($rows('SELECT id,parent_id,published,access FROM #__categories'));
    $zCats = ZOO_ENABLED ? keyed($rows('SELECT id,application_id,name,parent,published,params FROM #__zoo_category')) : [];
    $zApps = ZOO_ENABLED ? keyed($rows('SELECT id,name,alias FROM #__zoo_application')) : [];
    $menuRows = $rows('SELECT id,parent_id,home,menutype,title,link,params,access,published,publish_up,publish_down
        FROM #__menu WHERE client_id=0');
    $menuTree = keyed($menuRows);
    $menus = [];
    foreach ($menuRows as $m) {
        if ((int)$m['id'] <= 1 || (int)$m['published'] !== 1
            || !in_array((int)$m['access'], $levels, true) || !inWindow($m, $now)) {
            continue;
        }
        $p = (int)$m['parent_id'];
        $visited = [];
        $parentAllowed = true;
        while ($p > 1) {
            if (isset($visited[$p]) || !isset($menuTree[$p]) || (int)$menuTree[$p]['published'] !== 1
                || !in_array((int)$menuTree[$p]['access'], $levels, true) || !inWindow($menuTree[$p], $now)) {
                $parentAllowed = false;
                break;
            }
            $visited[$p] = true;
            $p = (int)$menuTree[$p]['parent_id'];
        }
        if (!$parentAllowed) {
            continue;
        }
        $mp = params($m['params']);
        $m['blocked'] = noindex($mp);
        parse_str((string)parse_url($m['link'], PHP_URL_QUERY), $q);
        $m['kind'] = '';
        $m['target'] = 0;
        if (($q['option'] ?? '') === 'com_content' && ($q['view'] ?? '') === 'article') {
            $m['kind'] = 'article';
            $m['target'] = (int)($q['id'] ?? 0);
        } elseif (($q['option'] ?? '') === 'com_zoo') {
            if (($q['view'] ?? '') === 'item') {
                $m['kind'] = 'zitem';
                $m['target'] = (int)($mp['item_id'] ?? 0);
            } elseif (($q['view'] ?? '') === 'category') {
                $m['kind'] = 'zcat';
                $m['target'] = (int)($mp['category'] ?? 0);
            }
        }
        if ($m['target'] > 0) {
            $menus[] = $m;
        }
    }

    $zoo = null;
    if (ZOO_ENABLED) {
        $zooConfig = JPATH_ADMINISTRATOR . '/components/com_zoo/config.php';
        if (!is_file($zooConfig)) {
            throw new RuntimeException('ZOO is enabled but not installed.');
        }
        require_once $zooConfig;
        $zoo = \App::getInstance('zoo');
    }

    $urls = [];
    $stats = [];
    $samples = [];
    $excluded = [];
    $issues = [];
    $errors = [];
    $skip = static function (string $why) use (&$excluded): void {
        $excluded[$why] = ($excluded[$why] ?? 0) + 1;
    };
    $add = static function (string $group, string $link, string $label) use (
        &$urls, &$stats, &$samples, &$issues, &$errors, $skip, $verbose
    ): void {
        try {
            $url = siteUrl($link);
            if (isset($urls[$url])) {
                $skip('Duplicate URL');
                $issues[] = 'Duplicate: ' . $label . ' | ' . $url;
                return;
            }
            if (str_contains($url, '/component/') || str_contains($url, '?')) {
                $skip('Non-SEF route');
                $issues[] = 'Excluded, review routing: ' . $label . ' | ' . $url;
                return;
            }
            $urls[$url] = $label;
            $stats[$group] = ($stats[$group] ?? 0) + 1;
            if (count($samples[$group] ?? []) < 3) {
                $samples[$group][] = $url;
            }
            if ($verbose) {
                echo $group . ' | ' . $label . ' | ' . $url . "\n";
            }
        } catch (Throwable $e) {
            $errors[] = $label . ': ' . $e->getMessage();
        }
    };

    foreach ($rows('SELECT id,title,alias,catid,state,access,publish_up,publish_down,metadata,attribs,language FROM #__content') as $r) {
        if ((int)$r['state'] !== 1 || !in_array((int)$r['access'], $levels, true)
            || !inWindow($r, $now) || !ancestorAllowed((int)$r['catid'], $jCats, $levels, false)
            || noindex(params($r['metadata'])) || noindex(params($r['attribs']))) {
            $skip('Joomla article not public / noindex');
            continue;
        }
        $m = directMenu($menus, 'article', (int)$r['id']);
        if ($m && $m['blocked']) {
            $skip('Menu noindex');
            continue;
        }
        if ($m) {
            $link = $m['link'] . '&Itemid=' . (int)$m['id'];
        } else {
            $link = \Joomla\Component\Content\Site\Helper\RouteHelper::getArticleRoute(
                $r['id'] . ':' . $r['alias'], (int)$r['catid'], $r['language']
            );
        }
        $add('Joomla articles', $link, $r['title']);
    }

    foreach ($zCats as $id => $r) {
        if (!isset($zApps[(int)$r['application_id']])
            || !ancestorAllowed($id, $zCats, $levels, true)
            || noindex(params($r['params']))) {
            $skip('ZOO category unpublished / noindex');
            continue;
        }
        $m = directMenu($menus, 'zcat', $id);
        if ($m && $m['blocked']) {
            $skip('Menu noindex');
            continue;
        }
        $category = $zoo->table->category->get($id);
        if (!$category) {
            $errors[] = 'ZOO category #' . $id . ' could not be loaded';
            continue;
        }
        $add('ZOO categories: ' . $zApps[(int)$r['application_id']]['name'],
            $m ? $m['link'] . '&Itemid=' . (int)$m['id'] : $zoo->route->category($category, false),
            $r['name']);
    }

    $related = [];
    foreach ((ZOO_ENABLED ? $rows('SELECT item_id,category_id FROM #__zoo_category_item') : []) as $rel) {
        $related[(int)$rel['item_id']][] = (int)$rel['category_id'];
    }
    foreach ((ZOO_ENABLED ? $rows('SELECT id,application_id,type,name,state,access,publish_up,publish_down,params FROM #__zoo_item') : []) as $r) {
        $id = (int)$r['id'];
        $appId = (int)$r['application_id'];
        if (!isset($zApps[$appId]) || (int)$r['state'] !== 1 || !in_array((int)$r['access'], $levels, true)
            || !inWindow($r, $now) || noindex(params($r['params']))) {
            $skip('ZOO item not public / noindex');
            continue;
        }
        $m = directMenu($menus, 'zitem', $id);
        if ($m && $m['blocked']) {
            $skip('Menu noindex');
            continue;
        }
        if (!$m && !ZOO_ALL_TYPES && !in_array($r['type'], ZOO_TYPES, true)) {
            $skip('ZOO type not selected: ' . $r['type']);
            continue;
        }
        if (!$m && isset($related[$id])) {
            $visible = array_filter($related[$id], static fn($cid) => $cid > 0 &&
                ancestorAllowed($cid, $zCats, $levels, true));
            if (!$visible) {
                $skip('ZOO item without published category');
                continue;
            }
        }
        $item = $zoo->table->item->get($id);
        if (!$item) {
            $errors[] = 'ZOO item #' . $id . ' could not be loaded';
            continue;
        }
        $add('ZOO items: ' . $zApps[$appId]['name'],
            $m ? $m['link'] . '&Itemid=' . (int)$m['id'] : $zoo->route->item($item, false),
            $r['name']);
    }

    // HTTP-noindex ausschließen, sonstige HTTP-Fehler verhindern die Veröffentlichung.
    $httpOk = 0;
    $noCanonical = 0;
    $httpNoindex = 0;
    if ($checkHttp) {
        $total = count($urls);
        echo "\nHTTP check: " . $total . " URLs (may take several minutes)\n";
        $i = 0;
        $transportErrors = 0;
        foreach ($urls as $url => $label) {
            [$result, $reason] = inspectHttp($url);
            ++$i;
            if ($result === 'ok') {
                ++$httpOk;
                if ($reason === 'No canonical specified') {
                    ++$noCanonical;
                }
            } elseif ($result === 'noindex') {
                ++$httpNoindex;
                unset($urls[$url]);
                $skip('HTTP noindex');
                echo "  NOINDEX: " . $url . " | " . $reason . "\n";
            } else {
                $errors[] = $url . ' | ' . $reason;
                echo "  ERROR: " . $url . " | " . $reason . "\n";
            }
            $transportErrors = str_starts_with($reason, 'HTTP transport:') ? $transportErrors + 1 : 0;
            if ($transportErrors >= 5) {
                $errors[] = 'HTTP check aborted after five consecutive transport errors.';
                break;
            }
            if ($i % 25 === 0 || $i === $total) {
                echo "  " . $i . '/' . $total . " checked\n";
            }
            usleep(HTTP_DELAY_US);
        }
    }
    // XML im Speicher erstellen und gegen das offizielle lokale XSD prüfen.
    $doc = new DOMDocument('1.0', 'UTF-8');
    $doc->formatOutput = true;
    $set = $doc->createElementNS(NS, 'urlset');
    $doc->appendChild($set);
    ksort($urls);
    foreach ($urls as $url => $label) {
        $node = $doc->createElementNS(NS, 'url');
        $loc = $doc->createElementNS(NS, 'loc');
        $loc->appendChild($doc->createTextNode($url));
        $node->appendChild($loc);
        $set->appendChild($node);
    }
    $xml = $doc->saveXML();
    $roundtrip = new DOMDocument();
    if ($xml === false || !$roundtrip->loadXML($xml, LIBXML_NONET)
        || $roundtrip->getElementsByTagNameNS(NS, 'loc')->length !== count($urls)) {
        throw new RuntimeException('XML check failed.');
    }
    if (!$urls || count($urls) > 50000 || strlen($xml) > 50 * 1024 * 1024
        || !$roundtrip->schemaValidate($schema)) {
        throw new RuntimeException('XSD check failed, no URLs, or sitemap protocol limit exceeded.');
    }
    echo "\nJOOMLA / ZOO SITEMAP 0.1.0 | " . ($publish ? 'PUBLISH' : 'DRY RUN')
        . " | Guest access levels: " . implode(', ', $levels) . "\n";
    echo "------------------------------------------------------------\n";
    echo "Discovered URLs before optional HTTP noindex filtering:\n";
    ksort($stats);
    foreach ($stats as $group => $count) {
        printf("%-42s %6d\n", $group, $count);
        foreach ($samples[$group] as $url) {
            echo "  " . $url . "\n";
        }
    }
    echo "\nExcluded:\n";
    ksort($excluded);
    foreach ($excluded as $why => $count) {
        printf("%-50s %6d\n", $why, $count);
    }
    echo "\nRouting notes: " . count($issues) . "\n";
    foreach ($verbose ? $issues : array_slice($issues, 0, 20) as $issue) {
        echo "  " . $issue . "\n";
    }
    echo "Errors: " . count($errors) . "\n";
    foreach ($verbose ? $errors : array_slice($errors, 0, 20) as $error) {
        echo "  " . $error . "\n";
    }
    if ($checkHttp) {
        echo "HTTP OK: " . $httpOk . " | without canonical: " . $noCanonical
            . " | HTTP noindex excluded: " . $httpNoindex . "\n";
    } else {
        echo "HTTP check not run.\n";
    }
    echo "URLs: " . count($urls) . " | XML syntax and XSD: OK | Bytes: " . strlen($xml) . "\n";
    if ($errors || !$urls || ($checkHttp && $httpOk !== count($urls))) {
        echo "Existing sitemap preserved: validation failed.\n";
        exit(1);
    }
    if (!$publish) {
        echo "No sitemap file changed.\n";
        exit(0);
    }
    // Erst nach allen Prüfungen atomar ersetzen.
    $tmp = tempnam($root, '.joomla-sitemap-');
    if ($tmp === false) {
        throw new RuntimeException('Could not create temporary file.');
    }
    try {
        if (file_put_contents($tmp, $xml, LOCK_EX) !== strlen($xml)
            || !chmod($tmp, 0644) || !rename($tmp, $root . '/sitemap.xml')) {
            throw new RuntimeException('Could not safely publish sitemap.');
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
    echo "Sitemap published: " . $root . "/sitemap.xml\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
