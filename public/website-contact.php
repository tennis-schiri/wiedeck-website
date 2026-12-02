<?php
declare(strict_types=1);
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
$lang = ($_POST['lang'] ?? '') === 'en' ? 'en' : 'de';
$en = $lang === 'en';
function finish(int $status, string $de, string $eng): void {
    global $en, $lang;
    http_response_code($status);
    $message = $en ? $eng : $de;
    if (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        $back = $en ? '/en/websites.html#anfrage' : '/websites.html#anfrage';
        echo '<!doctype html><html lang="'.$lang.'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>MW – '.($en?'Enquiry':'Anfrage').'</title><style>body{font:16px/1.6 system-ui,sans-serif;background:#111920;color:#f2f6f8;margin:0;padding:40px 20px}main{max-width:620px;margin:auto}a{color:#d2e7f4}</style><main><h1>'.($en?'Website enquiry':'Website-Anfrage').'</h1><p>'.htmlspecialchars($message, ENT_QUOTES, 'UTF-8').'</p><p><a href="'.$back.'">'.($en?'Back to the form':'Zurück zum Formular').'</a></p></main></html>';
    }
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); finish(405, 'Bitte nutze das Kontaktformular.', 'Please use the contact form.');
}
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (($origin !== '' && !in_array($origin, ['https://www.wiedeck.de','https://wiedeck.de'], true)) || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    finish(403, 'Diese Anfrage wurde nicht akzeptiert.', 'This request was not accepted.');
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768) finish(413, 'Die Anfrage ist zu groß.', 'The request is too large.');
function field(string $key, int $max): string {
    $v = $_POST[$key] ?? '';
    if (!is_string($v) || strlen($v) > $max * 4 || !preg_match('//u', $v)) {
        finish(400, 'Bitte prüfe deine Eingaben.', 'Please check your entries.');
    }
    $v = trim($v);
    if ((function_exists('mb_strlen') ? mb_strlen($v,'UTF-8') : strlen($v)) > $max || strpos($v, "\0") !== false) {
        finish(400, 'Bitte prüfe deine Eingaben.', 'Please check your entries.');
    }
    return $v;
}
if (field('fax',200) !== '') finish(400, 'Die Anfrage wurde nicht angenommen.', 'The request was not accepted.');
$name=field('name',120); $email=field('email',254); $org=field('organisation',160);
$website=field('website',500); $project=field('project',20); $message=field('message',4000);
if ($name==='' || $message==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$email) || !in_array($project,['new','redesign','other'],true) || ($website!=='' && (!filter_var($website,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($website,PHP_URL_SCHEME)),['http','https'],true)))) {
    finish(400, 'Bitte gib einen Namen, eine gültige E-Mail-Adresse und eine Nachricht ein. Prüfe auch die Website-Adresse.', 'Please enter a name, a valid email address and a message. Check the website URL as well.');
}
// Anonymous abuse protection: five requests per client, 40 overall per 15 minutes.
$store = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'mw-contact-'.hash('sha256',__DIR__).'.json';
$handle=@fopen($store,'c+');
if (!$handle || !flock($handle, LOCK_EX)) { if ($handle) fclose($handle); finish(503, 'Der Versand ist gerade nicht verfügbar. Bitte nutze die E-Mail-Adresse.', 'Sending is temporarily unavailable. Please use the email address.'); }
@chmod($store,0600);
$raw=stream_get_contents($handle); $state=json_decode($raw?:'{}',true);
if (!is_array($state) || !isset($state['key']) || !is_string($state['key']) || !isset($state['events']) || !is_array($state['events'])) $state=['key'=>bin2hex(random_bytes(32)),'events'=>[]];
$now=time(); $client=hash_hmac('sha256',$_SERVER['REMOTE_ADDR']??'unknown',$state['key']);
$state['events']=array_values(array_filter($state['events'],static function($event) use($now){return is_array($event)&&isset($event['t'],$event['c'])&&is_int($event['t'])&&$event['t']>$now-900;}));
$clientCount=0; foreach($state['events'] as $event){if($event['c']===$client)$clientCount++;}
if($clientCount>=5 || count($state['events'])>=40){flock($handle,LOCK_UN);fclose($handle);header('Retry-After: 900');finish(429,'Zu viele Anfragen. Bitte versuche es in 15 Minuten erneut.','Too many requests. Please try again in 15 minutes.');}
$state['events'][]=['t'=>$now,'c'=>$client];
rewind($handle);ftruncate($handle,0);$written=fwrite($handle,json_encode($state));fflush($handle);flock($handle,LOCK_UN);fclose($handle);
if($written===false)finish(503,'Der Versand ist gerade nicht verfügbar. Bitte nutze die E-Mail-Adresse.','Sending is temporarily unavailable. Please use the email address.');
$types=['new'=>'Neue Website','redesign'=>'Überarbeitung','other'=>'Sonstiges'];
$body="Neue Website-Anfrage über wiedeck.de\n\nName: ".$name."\nE-Mail: ".$email."\nOrganisation: ".$org."\nProjekt: ".$types[$project]."\nBestehende Website: ".$website."\n\nNachricht:\n".$message."\n";
$headers="From: MW Website-Anfragen <michael@wiedeck.de>\r\nReply-To: ".$email."\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
$accepted=@mail('michael@wiedeck.de','Website-Anfrage ueber wiedeck.de',$body,$headers);
if(!$accepted) finish(503,'Die Nachricht konnte nicht versendet werden. Bitte schreibe direkt an michael@wiedeck.de.','The message could not be sent. Please email michael@wiedeck.de directly.');
finish(200,'Vielen Dank! Deine Anfrage wurde an den Mailserver übergeben.','Thank you! Your enquiry has been handed to the mail server.');
