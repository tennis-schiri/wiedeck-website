<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
guard();
$error='';
$submittedShow=null;
$ratingLabels=['score_location'=>'Location','score_ambience'=>'Atmosphäre','score_service'=>'Service','score_value'=>'Preis-Leistung'];
$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$clubId=(string)($_GET['club']??$_POST['club_id']??'');
if($_SERVER['REQUEST_METHOD']==='POST'){
    verify_csrf();
    $action=(string)($_POST['action']??'');
    if($action==='new_club'){
        $name=mb_substr(trim((string)($_POST['name']??'')),0,140);
        $city=mb_substr(trim((string)($_POST['city']??'')),0,100);
        $category=in_array($_POST['category']??'', ['Clubs & kleine Bühnen','Andere Bühnen & besondere Orte'],true)?$_POST['category']:'Andere Bühnen & besondere Orte';
        $address=mb_substr(trim((string)($_POST['address']??'')),0,320);
        if($name===''||$city==='')$error='Name und Stadt eingeben.';
        else{
            $clubId='comedy-own-'.bin2hex(random_bytes(7));
            db()->prepare('INSERT INTO comedy_clubs(id,name,city,category,address) VALUES(?,?,?,?,?)')->execute([$clubId,$name,$city,$category,$address]);
            redirect('comedy.php?club='.rawurlencode($clubId));
        }
    }
    elseif($action==='save_club'){
        $name=mb_substr(trim((string)($_POST['name']??'')),0,140);
        $city=mb_substr(trim((string)($_POST['city']??'')),0,100);
        $website=mb_substr(trim((string)($_POST['website']??'')),0,320);
        $addressRaw=$_POST['address']??null;
        $address=is_string($addressRaw)?mb_substr(trim($addressRaw),0,320):'';
        $repeatRaw=$_POST['repeat_confirmed']??null;
        $repeatValue=in_array($repeatRaw,['0','1'],true)?(int)$repeatRaw:null;
        $category=in_array($_POST['category']??'', ['Clubs & kleine Bühnen','Andere Bühnen & besondere Orte'],true)?$_POST['category']:'Andere Bühnen & besondere Orte';
        if($name===''||$city==='')$error='Name und Stadt eingeben.';
        elseif($website!==''&&(!filter_var($website,FILTER_VALIDATE_URL)||!str_starts_with($website,'https://')))$error='Nur HTTPS-Websites zulässig.';
        elseif($repeatRaw!==null&&!in_array($repeatRaw,['','0','1'],true))$error='Ungültige Angabe zu früheren Besuchen.';
        else{
            $stmt=db()->prepare('UPDATE comedy_clubs SET name=?,city=?,category=?,website=?,address=CASE WHEN ? THEN ? ELSE address END,repeat_confirmed=CASE WHEN ? THEN ? ELSE repeat_confirmed END,updated_at=CURRENT_TIMESTAMP WHERE id=?');
            $stmt->execute([$name,$city,$category,$website,is_string($addressRaw)?1:0,$address,$repeatRaw!==null?1:0,$repeatValue,$clubId]);
            redirect('comedy.php?club='.rawurlencode($clubId).'&saved=1');
        }
    }
    elseif($action==='save_retrospective'){
        $exists=db()->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');$exists->execute([$clubId]);
        if(!$exists->fetchColumn())$error='Club nicht gefunden.';
        else{
            $error=save_retrospective_rating(true,$clubId,$_POST)??'';
            if($error==='')redirect('comedy.php?club='.rawurlencode($clubId).'&saved=1');
        }
    }
    elseif($action==='new_show'){
        $exists=db()->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');$exists->execute([$clubId]);
        if(!$exists->fetchColumn())$error='Club nicht gefunden.';
        else{
            db()->prepare('INSERT INTO comedy_shows(club_id) VALUES(?)')->execute([$clubId]);
            redirect('comedy.php?club='.rawurlencode($clubId).'&show='.db()->lastInsertId());
        }
    }
    elseif($action==='save_show'){
        $showId=(int)($_POST['show_id']??0);
        $date=trim((string)($_POST['show_date']??''));
        $title=mb_substr(trim((string)($_POST['title']??'')),0,200);
        $comedians=mb_substr(trim((string)($_POST['comedians']??'')),0,6000);
        $notes=mb_substr(trim((string)($_POST['notes']??'')),0,12000);
        $report=mb_substr(trim((string)($_POST['report_text']??'')),0,12000);
        $status=($_POST['status']??'draft')==='published'?'published':'draft';
        $find=db()->prepare('SELECT * FROM comedy_shows WHERE id=? AND club_id=?');
        $find->execute([$showId,$clubId]);$found=$find->fetch();
        $ratings=[];$invalidRating=false;
        foreach($ratingLabels as $key=>$label){
            if(!array_key_exists($key,$_POST)){$ratings[$key]=$found[$key]??null;continue;}
            $raw=$_POST[$key]??'';
            if(!is_string($raw)||($raw!==''&&!preg_match('/^[1-5]$/D',$raw)))$invalidRating=true;
            $ratings[$key]=is_string($raw)&&preg_match('/^[1-5]$/D',$raw)?(int)$raw:null;
        }
        $revisit=!array_key_exists('revisit',$_POST)?($found['revisit']??''):(in_array($_POST['revisit'], ['Ja','Vielleicht','Nein'],true)?$_POST['revisit']:'');
        $submittedShow=['show_date'=>$date,'title'=>$title,'comedians'=>$comedians,'notes'=>$notes,
            'report_text'=>$report,'status'=>$status,'revisit'=>$revisit]+$ratings; // Keep POST data when validation fails.
        if(!$found)$error='Auftritt nicht gefunden.';
        elseif($date==='')$error='Bitte nur das Besuchsdatum eintragen. Alle anderen Felder sind freiwillig; deine bisherigen Eingaben bleiben erhalten.';
        elseif(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))$error='Datum ungültig. Deine bisherigen Eingaben bleiben erhalten.';
        elseif($invalidRating)$error='Bitte 1 bis 5 Sterne auswählen oder leer lassen.';
        else{
            $assessedAt=next_assessment_time($found,$ratings+['revisit'=>$revisit],array_merge(array_keys($ratingLabels),['revisit']));
            $publishedAt=$status==='published'?($found['published_at']?:gmdate('Y-m-d H:i:s')):null;
            db()->prepare('UPDATE comedy_shows SET show_date=?,title=?,comedians=?,notes=?,report_text=?,status=?,published_at=?,score_location=?,score_ambience=?,score_service=?,score_value=?,revisit=?,rating_assessed_at=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND club_id=?')
               ->execute([$date,$title,$comedians,$notes,$report,$status,$publishedAt,$ratings['score_location'],$ratings['score_ambience'],$ratings['score_service'],$ratings['score_value'],$revisit,$assessedAt,$showId,$clubId]);
            redirect('comedy.php?club='.rawurlencode($clubId).'&show='.$showId.'&saved=1');
        }
    }
    elseif($action==='delete_show'){
        $showId=(int)($_POST['show_id']??0);
        db()->prepare('DELETE FROM comedy_shows WHERE id=? AND club_id=?')->execute([$showId,$clubId]);
        redirect('comedy.php?club='.rawurlencode($clubId));
    }
    elseif($action==='delete_club'){
        db()->prepare('DELETE FROM comedy_clubs WHERE id=?')->execute([$clubId]);
        redirect('comedy.php');
    }
}
$clubsQuery=db()->prepare('SELECT c.*,COUNT(s.id) AS shows,
    SUM(CASE WHEN s.show_date!="" AND s.show_date<=? THEN 1 ELSE 0 END) AS actual_visits,
    SUM(CASE WHEN s.status="published" THEN 1 ELSE 0 END) AS published
    FROM comedy_clubs c LEFT JOIN comedy_shows s ON s.club_id=c.id
    GROUP BY c.id ORDER BY c.category,c.name COLLATE NOCASE');
$clubsQuery->execute([$today]);$clubs=$clubsQuery->fetchAll();
if($clubId==='')$clubId=(string)($clubs[0]['id']??'');
$club=null;foreach($clubs as $row){if($row['id']===$clubId){$club=$row;break;}}
$shows=[];$show=null;$showId=(int)($_GET['show']??$_POST['show_id']??0);
if($club){
    $stmt=db()->prepare('SELECT * FROM comedy_shows WHERE club_id=? ORDER BY show_date DESC,id DESC');$stmt->execute([$clubId]);
    $shows=$stmt->fetchAll();
    if($showId===0)$showId=(int)($shows[0]['id']??0);
    foreach($shows as $row){if((int)$row['id']===$showId){$show=$row;break;}}
    if($show && $submittedShow!==null && $error!=='' && (int)($_POST['show_id']??0)===$showId){
        $show=array_replace($show,$submittedShow);
    }
}
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Comedy-Redaktion · wiedeck.de</title>
<link rel="stylesheet" href="admin.css?v=6"><script defer src="visits-draft.js?v=2"></script></head><body>
<header class="bar"><a href="index.php">← Restaurant-Redaktion</a><strong>MW / Comedy-Redaktion</strong><a href="../comedy.html">Comedy-Seite ↗</a></header>
<main class="shell"><div class="editor-title"><div><span class="eyebrow">GEMEINSAME REDAKTION</span><h2>Meine Comedy-Clubs</h2><p>Clubs bewerten, Auftritte zählen – Comedians erfassen, nicht bewerten. Kein Bericht ist Pflicht.</p></div></div>
<?php if($error):?><p class="alert" role="alert"><?=esc($error)?></p><?php endif;?>
<?php if(isset($_GET['saved'])):?><p class="success">Änderungen gespeichert.</p><?php endif;?>
<div class="dashboard"><aside class="sidebar"><h1>Comedy-Locations</h1><p><?=count($clubs)?> Clubs und Bühnen</p>
<form method="post" class="add"><input type="hidden" name="csrf" value="<?=esc(csrf())?>">
<input name="name" placeholder="Neuer Club" required><input name="city" placeholder="Stadt" required><input name="address" placeholder="Adresse" maxlength="320">
<select name="category"><option>Clubs &amp; kleine Bühnen</option><option>Andere Bühnen &amp; besondere Orte</option></select>
<button name="action" value="new_club">+ Club hinzufügen</button></form>
<nav class="restaurant-list"><?php foreach($clubs as $c):?><a class="<?=$clubId===$c['id']?'active':''?>" href="?club=<?=rawurlencode($c['id'])?>">
<strong><?=esc($c['name'])?></strong><small><?=esc($c['city'])?> · <?=(int)$c['actual_visits']?> Besuche · <?=(int)$c['published']?> freigegeben</small></a><?php endforeach;?></nav>
<a class="backup" href="index.php?action=backup">Gesamtsicherung (Restaurants + Comedy) ↗</a>
</aside><section class="editor"><?php if($club):?>
<div class="editor-title"><div><span class="eyebrow">CLUB-STAMMDATEN</span><h2><?=esc($club['name'])?></h2><p><?=esc($club['city'])?> · <?=(int)$club['actual_visits']?> Besuche<?=((int)$club['actual_visits']>1||(int)$club['repeat_confirmed']===1?' · Mehrfach besucht':'')?></p></div></div>
<form method="post" class="editor-form"><input type="hidden" name="csrf" value="<?=esc(csrf())?>">
<input type="hidden" name="club_id" value="<?=esc($clubId)?>">
<fieldset><legend>Location</legend><div class="two">
<label class="field"><span>Name</span><input name="name" value="<?=esc($club['name'])?>" required></label>
<label class="field"><span>Stadt</span><input name="city" value="<?=esc($club['city'])?>" required></label>
<label class="field"><span>Kategorie</span><select name="category"><?php foreach(['Clubs & kleine Bühnen','Andere Bühnen & besondere Orte'] as $cat):?><option value="<?=esc($cat)?>" <?=$club['category']===$cat?'selected':''?>><?=esc($cat)?></option><?php endforeach;?></select></label>
<label class="field"><span>Adresse</span><input name="address" maxlength="320" value="<?=esc($club['address'])?>"></label>
<label class="field"><span>Website (https://)</span><input name="website" value="<?=esc($club['website'])?>"></label>
</div>
<label class="field"><span>Schon mehrfach besucht? (öffentlich)</span><select name="repeat_confirmed"><option value="">Unbekannt / automatisch</option><option value="1" <?=$club['repeat_confirmed']!==null&&(int)$club['repeat_confirmed']===1?'selected':''?>>Ja</option><option value="0" <?=$club['repeat_confirmed']!==null&&(int)$club['repeat_confirmed']===0?'selected':''?>>Nein</option></select></label>
<p class="help">Frühere Besuche ohne Datum kannst du hier bestätigen. Ab zwei erfassten öffentlichen Besuchen wird „Mehrfach besucht“ automatisch angezeigt. Keine Besuchszahl wird ergänzt.</p>
<button class="primary" name="action" value="save_club">Club speichern</button></fieldset>
</form>
<?php retrospective_form(true,$clubId);?>
<div class="comedy-show-head"><div><h3>Besuche &amp; Shows</h3><p>Jeder datierte, stattgefundene Besuch wird gezählt. Comedians bitte einzeln pro Zeile erfassen – auch wenn du keinen Bericht schreiben willst.</p></div>
<form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="club_id" value="<?=esc($clubId)?>">
<button class="primary" name="action" value="new_show">+ Besuch zählen</button></form></div>
<?php if($shows):?><nav class="comedy-show-list"><?php foreach($shows as $s):?><a class="<?=$showId===(int)$s['id']?'active':''?>" href="?club=<?=rawurlencode($clubId)?>&show=<?=$s['id']?>">
<?=esc($s['show_date']?:'Datum offen')?> · <?=esc($s['title']?:'Auftritt #'.$s['id'])?>
<small><?=$s['status']==='published'?'Öffentlich':'Privat'?> <?=$s['report_text']!==''?'· mit Bericht':''?></small></a><?php endforeach;?></nav><?php endif;?>
<?php if($show):?>
<form method="post" class="editor-form" id="comedy-editor-form" data-validation-error="<?=$error!==''?'1':'0'?>">
<input type="hidden" name="csrf" value="<?=esc(csrf())?>">
<input type="hidden" name="club_id" value="<?=esc($clubId)?>">
<input type="hidden" name="show_id" value="<?=$showId?>">
<input type="hidden" name="action" value="save_show">
<fieldset><legend>Show #<?=$showId?></legend>
<div class="two"><label class="field"><span>Datum</span><input name="show_date" type="date" value="<?=esc($show['show_date'])?>" required aria-required="true"></label>
<label class="field"><span>Show / Veranstaltungsreihe (optional)</span><input name="title" value="<?=esc($show['title'])?>"></label></div>
<label class="field"><span>Comedians (ein Name pro Zeile)</span><textarea name="comedians" rows="5" placeholder="Name 1&#10;Name 2&#10;Name 3"><?=esc($show['comedians'])?></textarea></label>
<label class="field"><span>Private Notizen (nicht öffentlich)</span><textarea name="notes" rows="3"><?=esc($show['notes'])?></textarea></label></fieldset>
<fieldset><legend>Location bewerten (optional)</legend>
<p class="help">1 bis 5 Sterne pro Kategorie. Nicht bewertete Kategorien bleiben leer. Die Bewertung gilt für diesen Besuch, nicht für die Künstler.</p>
<div class="two"><?php foreach($ratingLabels as $key=>$label):?><label class="field"><span><?=esc($label)?></span><select name="<?=$key?>"><option value="">Nicht bewertet</option><?php for($score=1;$score<=5;$score++):?><option value="<?=$score?>" <?=$show[$key]!==null&&(int)$show[$key]===$score?'selected':''?>><?=$score?> / 5 ★</option><?php endfor;?></select></label><?php endforeach;?></div>
<label class="field"><span>Würde ich wiederkommen?</span><select name="revisit"><option value="">Noch offen</option><?php foreach(['Ja','Vielleicht','Nein'] as $answer):?><option value="<?=$answer?>" <?=$show['revisit']===$answer?'selected':''?>><?=$answer?></option><?php endforeach;?></select></label>
</fieldset>
<fieldset><legend>Mein persönlicher Bericht (optional)</legend>
<p class="help">Notiere deine Eindrücke vom Abend, der Atmosphäre und der Location. Du kannst auch einfach nur den Besuch und die auftretenden Comedians festhalten – ohne Bericht und ohne Künstlerbewertungen.</p>
<label class="field"><span>Persönlicher Bericht</span><textarea name="report_text" rows="7" maxlength="12000"><?=esc($show['report_text'])?></textarea></label></fieldset>
<div class="publish"><label class="field"><span>Sichtbarkeit</span><select name="status">
<option value="draft" <?=$show['status']==='draft'?'selected':''?>>Privat – nur für mich zählen</option>
<option value="published" <?=$show['status']==='published'?'selected':''?>>Öffentlich – Besuch, Comedians und Location-Bewertung</option>
</select></label><button class="primary" type="submit">Besuch speichern</button></div>
<p class="help">Nur das Datum ist Pflicht. Titel, Comedians, Notizen und Bericht sind freiwillig. Nach deiner öffentlichen Freigabe werden der Besuch und die optionale Location-Bewertung angezeigt; die große Berichtskarte erscheint nur, wenn du einen persönlichen Text veröffentlichst.</p>
</form>
<details class="danger-zone"><summary>Diesen Besuch löschen</summary><form method="post">
<input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="club_id" value="<?=esc($clubId)?>">
<input type="hidden" name="show_id" value="<?=$showId?>"><button class="danger" name="action" value="delete_show">Besuch endgültig löschen</button></form></details>
<?php endif;?>
<details class="danger-zone"><summary>Club samt allen Besuchen löschen</summary><p>Diese Aktion löscht den Club und alle zugehörigen Shows dauerhaft.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="club_id" value="<?=esc($clubId)?>">
<button class="danger" name="action" value="delete_club">Club endgültig löschen</button></form></details>
<?php endif;?></section></div></main></body></html>
