<?php
/* Avaliações do Google para o site.
   Devolve JSON: {ok, rating, total, googleUrl, fonte, reviews:[{author,rating,text,when,time,photo}]}

   Duas fontes, por esta ordem:
     1. Google Places API (New), se houver $GOOGLE_API_KEY no config.php.
        É o Google direto, sem intermediário. Devolve no máximo 5 avaliações,
        escolhidas pelo Google por relevância (não há forma de pedir as mais
        recentes; está documentado assim).
     2. Featurable, como estava. Fica como rede de segurança: se a chave falhar
        ou não existir, o site continua a funcionar como funcionava.

   Em caso de erro, devolve o último cache válido ou {ok:false} (o site mostra
   então os depoimentos escolhidos que estão no index.html). */

/* Um aviso do PHP impresso antes do JSON estraga a resposta toda. */
@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
require __DIR__ . '/config.php';

/* Defesa: um config.php antigo não tem as variáveis novas. */
$GOOGLE_API_KEY       = isset($GOOGLE_API_KEY)       ? trim((string)$GOOGLE_API_KEY)       : '';
$GOOGLE_PLACE_ID      = isset($GOOGLE_PLACE_ID)      ? trim((string)$GOOGLE_PLACE_ID)      : '';
$GOOGLE_PLACE_QUERY   = isset($GOOGLE_PLACE_QUERY)   ? trim((string)$GOOGLE_PLACE_QUERY)   : 'Vívono Pizzeria, R. José Silvestre 12, 2640-497 Mafra, Portugal';
$FEATURABLE_WIDGET_ID = isset($FEATURABLE_WIDGET_ID) ? trim((string)$FEATURABLE_WIDGET_ID) : '';
$MIN_RATING           = isset($MIN_RATING)           ? (int)$MIN_RATING                    : 4;
$MAX_REVIEWS          = isset($MAX_REVIEWS)          ? (int)$MAX_REVIEWS                   : 6;
$CACHE_HOURS          = isset($CACHE_HOURS)          ? (float)$CACHE_HOURS                 : 12;

$CACHE_FILE    = __DIR__ . '/cache-reviews-v2.json';
$CONTA_FILE    = __DIR__ . '/cache-contador-google.json';
/* Travão de custo. O Google dá 1000 consultas gratuitas por mês neste SKU e
   cobra 25 USD por mil acima disso. Com 12 horas de cache gastamos cerca de
   60 por mês, mas se a cache deixasse de gravar cada visita ao site viraria
   uma consulta, e a conta disparava. Daí este tecto. */
$GOOGLE_TETO_MES = isset($GOOGLE_TETO_MES) ? (int)$GOOGLE_TETO_MES : 800;
$PLACE_ID_FILE = __DIR__ . '/cache-place-id.txt';

function out($arr){ echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
function read_json($f){ if (is_file($f)) { $d = json_decode(file_get_contents($f), true); if (is_array($d)) return $d; } return null; }

/* Tempo relativo em PT a partir de uma data ISO ("hoje", "há 3 dias", "há 2 meses", "há 1 ano") */
function rel_time_pt($iso){
    $t = strtotime((string)$iso); if (!$t) return '';
    $diff = time() - $t; if ($diff < 0) $diff = 0;
    $d = intdiv($diff, 86400);
    if ($d <= 0)  return 'hoje';
    if ($d === 1) return 'ontem';
    if ($d < 7)   return 'há ' . $d . ' dias';
    if ($d < 30)  { $w = intdiv($d, 7);   return $w === 1 ? 'há 1 semana' : 'há ' . $w . ' semanas'; }
    if ($d < 365) { $m = intdiv($d, 30);  return $m === 1 ? 'há 1 mês'    : 'há ' . $m . ' meses'; }
    $y = intdiv($d, 365); return $y === 1 ? 'há 1 ano' : 'há ' . $y . ' anos';
}

function http_get($url, $headers = []){
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$code, $body];
}
function http_post_json($url, $payload, $headers = []){
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
    ]);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$code, $body];
}

/* ---------- Fonte 1: Google Places API (New) ---------- */

/* O Place ID descobre-se uma vez e fica guardado num ficheiro, para não
   gastar um pedido de pesquisa de cada vez. */
function google_place_id($key, $fixo, $query, $ficheiro){
    if ($fixo !== '') return $fixo;
    if (is_file($ficheiro)) { $id = trim(file_get_contents($ficheiro)); if ($id !== '') return $id; }
    list($code, $body) = http_post_json(
        'https://places.googleapis.com/v1/places:searchText',
        ['textQuery' => $query, 'languageCode' => 'pt-PT', 'maxResultCount' => 1],
        ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: places.id,places.displayName']
    );
    if ($code !== 200) return '';
    $j = json_decode($body, true);
    $id = $j['places'][0]['id'] ?? '';
    if ($id !== '') @file_put_contents($ficheiro, $id);
    return $id;
}

function google_reviews($key, $place_id, $min_rating, $max_reviews){
    if ($place_id === '') return null;
    list($code, $body) = http_get(
        'https://places.googleapis.com/v1/places/' . rawurlencode($place_id) . '?languageCode=pt-PT',
        ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: rating,userRatingCount,googleMapsUri,reviews']
    );
    if ($code !== 200) return null;
    $j = json_decode($body, true);
    if (!is_array($j)) return null;

    $reviews = [];
    foreach (($j['reviews'] ?? []) as $rv) {
        $rating = isset($rv['rating']) ? (int)$rv['rating'] : 5;
        if ($rating < $min_rating) continue;
        /* Preferir o texto ORIGINAL, como o cliente escreveu. */
        $text = trim((string)($rv['originalText']['text'] ?? ''));
        if ($text === '') $text = trim((string)($rv['text']['text'] ?? ''));
        if ($text === '') continue;
        $iso = (string)($rv['publishTime'] ?? '');
        $reviews[] = [
            'author' => $rv['authorAttribution']['displayName'] ?? 'Cliente Google',
            'rating' => $rating,
            'text'   => $text,
            'when'   => rel_time_pt($iso),
            'time'   => $iso,
            'photo'  => $rv['authorAttribution']['photoUri'] ?? '',
        ];
    }
    if (!$reviews) return null;

    /* O Google devolve por relevância; aqui mostramos as mais recentes primeiro. */
    usort($reviews, function ($a, $b) { return strcmp((string)$b['time'], (string)$a['time']); });

    return [
        'ok'        => true,
        'fonte'     => 'google',
        'rating'    => isset($j['rating']) ? round((float)$j['rating'], 1) : null,
        'total'     => $j['userRatingCount'] ?? null,
        'googleUrl' => $j['googleMapsUri'] ?? '',
        'reviews'   => array_slice($reviews, 0, $max_reviews),
    ];
}

/* ---------- Fonte 2: Featurable ---------- */

function featurable_reviews($widget_id, $min_rating, $max_reviews){
    if ($widget_id === '') return null;
    list($code, $body) = http_get('https://api.featurable.com/v2/widgets/' . rawurlencode($widget_id), ['Accept: application/json']);
    if ($code !== 200) return null;
    $j = json_decode($body, true);
    if (!$j || empty($j['success']) || empty($j['widget'])) return null;

    $w = $j['widget'];
    $summary = $w['gbpLocationSummary'] ?? [];
    $reviews = [];
    foreach (($w['reviews'] ?? []) as $rv) {
        $rating = isset($rv['rating']['value']) ? (int)$rv['rating']['value'] : 5;
        if ($rating < $min_rating) continue;
        $text = trim((string)($rv['originalText'] ?? ''));
        if ($text === '') $text = trim((string)($rv['text'] ?? ''));
        if ($text === '') continue;
        $iso = $rv['publishedAt'] ?? ($rv['createdAt'] ?? '');
        $reviews[] = [
            'author' => $rv['author']['name'] ?? 'Cliente Google',
            'rating' => $rating,
            'text'   => $text,
            'when'   => rel_time_pt($iso),
            'time'   => $iso,
            'photo'  => $rv['author']['avatarUrl'] ?? '',
        ];
    }
    if (!$reviews) return null;
    usort($reviews, function ($a, $b) { return strcmp((string)$b['time'], (string)$a['time']); });

    return [
        'ok'        => true,
        'fonte'     => 'featurable',
        'rating'    => isset($summary['rating']) ? round($summary['rating'], 1) : null,
        'total'     => $summary['reviewsCount'] ?? null,
        'googleUrl' => $summary['writeAReviewUri'] ?? '',
        'reviews'   => array_slice($reviews, 0, $max_reviews),
    ];
}

/* Quantas consultas ao Google este mês. Devolve false se já não se pode gastar. */
function google_pode_gastar($ficheiro, $teto){
    $mes = gmdate('Y-m');
    $d = read_json($ficheiro);
    if (!is_array($d) || ($d['mes'] ?? '') !== $mes) $d = ['mes' => $mes, 'n' => 0];
    if ($d['n'] >= $teto) return false;
    $d['n']++;
    return @file_put_contents($ficheiro, json_encode($d)) !== false;
}

/* ---------- Execução ---------- */

$cache = read_json($CACHE_FILE);

if (!function_exists('curl_init')) { if ($cache) out($cache['data']); out(['ok' => false, 'error' => 'no_curl']); }

/* Cache ainda válido */
if ($cache && isset($cache['fetched_at']) && (time() - $cache['fetched_at'] < $CACHE_HOURS * 3600)) { out($cache['data']); }

$data = null;

/* Só se fala com o Google quando a cache pode mesmo ser gravada. Sem isso,
   a consulta repetir-se-ia a cada visita e a conta subiria sem ninguém ver. */
$cache_grava = (is_file($CACHE_FILE) && is_writable($CACHE_FILE)) || (!is_file($CACHE_FILE) && is_writable(__DIR__));

if ($GOOGLE_API_KEY !== '' && $cache_grava && google_pode_gastar($CONTA_FILE, $GOOGLE_TETO_MES)) {
    $pid  = google_place_id($GOOGLE_API_KEY, $GOOGLE_PLACE_ID, $GOOGLE_PLACE_QUERY, $PLACE_ID_FILE);
    $data = google_reviews($GOOGLE_API_KEY, $pid, $MIN_RATING, $MAX_REVIEWS);
}

if ($data === null) { $data = featurable_reviews($FEATURABLE_WIDGET_ID, $MIN_RATING, $MAX_REVIEWS); }

if ($data === null) { if ($cache) out($cache['data']); out(['ok' => false, 'error' => 'sem_fonte']); }

@file_put_contents($CACHE_FILE, json_encode(['fetched_at' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE));
out($data);
