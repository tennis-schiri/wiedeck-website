<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: public, max-age=120');
// All clubs are public; only explicitly published shows contribute public counters.
$clubs=db()->query('SELECT id,name,city,category,website,repeat_confirmed FROM comedy_clubs
    ORDER BY category,name COLLATE NOCASE')->fetchAll();
$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$showsQuery=db()->prepare('SELECT s.id,s.club_id,s.show_date,s.title,s.comedians,s.report_text,
    s.published_at,s.rating_assessed_at,s.updated_at,s.score_location,s.score_ambience,s.score_service,s.score_value,s.revisit,c.name,c.city,c.category
    FROM comedy_shows s JOIN comedy_clubs c ON c.id=s.club_id
    WHERE s.status="published" AND s.show_date!="" AND s.show_date<=?
    ORDER BY s.published_at DESC,s.id DESC');
$showsQuery->execute([$today]);$shows=$showsQuery->fetchAll();
$totals=[];$reports=[];$featuredClubs=[];$latestRatings=[];$latestReturn=[];$actualCounts=[];
$scoreFields=['score_location','score_ambience','score_service','score_value'];
foreach($shows as $show){
    $id=$show['club_id'];
    if(!isset($totals[$id]))$totals[$id]=['shows'=>0,'comedians'=>[]];
    $totals[$id]['shows']++;
    // Count only recorded, occurred, published visits for the automatic repeat flag.
    if($show['show_date']<=$today){
        $actualCounts[$id][$show['show_date']]=true;
        $time=assessment_time($show);
        $order=$time.'/'.$show['show_date'].'/'.str_pad((string)$show['id'],20,'0',STR_PAD_LEFT);
        $scores=[];
        foreach($scoreFields as $field){
            $v=$show[$field];
            if($v!==null&&(int)$v>=1&&(int)$v<=5)$scores[$field]=(int)$v;
        }
        if($scores && (!isset($latestRatings[$id]) || $order>$latestRatings[$id]['order']))
            $latestRatings[$id]=['order'=>$order,'time'=>$time,'scores'=>$scores,'date'=>$show['show_date']];
        if(in_array($show['revisit'],['Ja','Vielleicht','Nein'],true)&&(!isset($latestReturn[$id])||$order>$latestReturn[$id]['order']))
            $latestReturn[$id]=['order'=>$order,'time'=>$time,'answer'=>$show['revisit']];
    }
    // Names per line; count unique names, regardless of the number of appearances.
    foreach(preg_split('/\r\n|\r|\n/u',(string)$show['comedians']) as $name){
        $name=trim($name);
        if($name!=='')$totals[$id]['comedians'][mb_strtolower($name,'UTF-8')]=$name;
    }
    if(trim($show['report_text'])!==''&&!isset($featuredClubs[$id])){
        $featuredClubs[$id]=true;
        $reports[]=['id'=>$id,'name'=>$show['name'],'city'=>$show['city'],
            'category'=>$show['category'],'show_date'=>$show['show_date'],
            'published_at'=>$show['published_at']];
    }
}
foreach(db()->query('SELECT * FROM comedy_retrospective WHERE status="published"')->fetchAll() as $retro){
    $id=$retro['venue_id'];$time=$retro['assessed_at'];$scores=[];
    foreach($scoreFields as $key)if(isset($retro[$key]))$scores[$key]=(int)$retro[$key];
    if(($scores||$retro['verdict']!=='')&&(!isset($latestRatings[$id])||$time>=$latestRatings[$id]['time']))
        $latestRatings[$id]=['time'=>$time,'scores'=>(object)$scores,'date'=>null,'retrospective'=>true,'verdict'=>$retro['verdict']];
    if(in_array($retro['revisit'],['Ja','Vielleicht','Nein'],true)&&(!isset($latestReturn[$id])||$time>=$latestReturn[$id]['time']))
        $latestReturn[$id]=['time'=>$time,'answer'=>$retro['revisit']];
}
foreach($clubs as &$club){
    $id=$club['id'];
    $club['show_count']=$totals[$id]['shows']??0;
    $club['comedians_count']=count($totals[$id]['comedians']??[]);
    $club['repeat_visit']=(int)$club['repeat_confirmed']===1||count($actualCounts[$id]??[])>=2;
    unset($club['repeat_confirmed']);
    $club['ratings']=$latestRatings[$id]['scores']??(object)[];
    $club['rating_date']=$latestRatings[$id]['date']??null;
    $club['rating_retrospective']=$latestRatings[$id]['retrospective']??false;
    if($club['rating_retrospective']){
        $club['assessment_date']=substr($latestRatings[$id]['time'],0,10);
        $club['rating_verdict']=$latestRatings[$id]['verdict'];
    }
    $club['revisit']=$latestReturn[$id]['answer']??null;
}
unset($club);
json_output(['directory'=>$clubs,'reports'=>$reports]);
