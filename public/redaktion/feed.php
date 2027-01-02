<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
// Only published visit entries may be shown publicly.
header('Cache-Control: public, max-age=120');
$today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$todaySql=db()->quote($today);
$rows=db()->query('SELECT
    r.id, r.name, r.city, r.cuisine, r.address,
    (SELECT COUNT(*) FROM visits all_visits
     WHERE all_visits.restaurant_id=r.id
       AND all_visits.status="published" AND all_visits.visit_date!="" AND all_visits.visit_date<='.$todaySql.') AS visit_count,
    MAX(v.visit_date) AS visit_date,
    MAX(v.published_at) AS published_at
    FROM restaurants r
    JOIN visits v ON v.restaurant_id=r.id
    WHERE v.status="published" AND v.visit_date!="" AND v.visit_date<='.$todaySql.'
      AND (TRIM(v.impression)!="" OR TRIM(v.food_text)!=""
           OR TRIM(v.ambience_text)!="" OR TRIM(v.service_text)!=""
           OR TRIM(v.value_text)!="" OR TRIM(v.highlights)!=""
           OR TRIM(v.shortcomings)!="" OR TRIM(v.verdict)!=""
           OR v.score_food IS NOT NULL OR v.score_meal IS NOT NULL OR v.score_drinks IS NOT NULL
           OR v.score_service IS NOT NULL OR v.score_ambience IS NOT NULL OR v.score_value IS NOT NULL)
    GROUP BY r.id,r.name,r.city,r.cuisine,r.address
    ORDER BY published_at DESC,visit_date DESC')->fetchAll();
$directory=db()->query('SELECT id,name,city,address,repeat_confirmed FROM restaurants
    WHERE id LIKE "place-%" OR EXISTS (
      SELECT 1 FROM visits v WHERE v.restaurant_id=restaurants.id AND v.status="published"
        AND v.visit_date!=""
    ) OR EXISTS (SELECT 1 FROM restaurant_retrospective rr WHERE rr.venue_id=restaurants.id AND rr.status="published")
    ORDER BY city COLLATE NOCASE,name COLLATE NOCASE')->fetchAll();
// A public visit with only a date is legitimate, but does not make a featured report.
$published=db()->query('SELECT restaurant_id AS id,COUNT(*) AS visit_count,COUNT(DISTINCT visit_date) AS visit_days
    FROM visits WHERE status="published" AND visit_date!="" AND visit_date<='.$todaySql.'
    GROUP BY restaurant_id')->fetchAll();
// Only the latest rated, published visit for each restaurant; never expose drafts or notes.
$counts=[];
foreach($published as $visit)$counts[$visit['id']]=(int)$visit['visit_days'];
foreach($directory as &$venue){
    $venue['repeat_visit']=(int)$venue['repeat_confirmed']===1||($counts[$venue['id']]??0)>=2;
    unset($venue['repeat_confirmed']);
}
unset($venue);
foreach($published as &$visit)unset($visit['visit_days']);
unset($visit);
$rated=db()->query('SELECT restaurant_id,visit_date,rating_assessed_at,updated_at,published_at,score_food,score_meal,score_drinks,score_service,score_ambience,score_value
    FROM visits WHERE status="published" AND visit_date!="" AND visit_date<='.$todaySql.' AND
    (score_food IS NOT NULL OR score_meal IS NOT NULL OR score_drinks IS NOT NULL OR score_service IS NOT NULL OR score_ambience IS NOT NULL OR score_value IS NOT NULL)
    ORDER BY COALESCE(rating_assessed_at,updated_at,published_at) DESC,visit_date DESC,id DESC')->fetchAll();
$ratings=[];
foreach($rated as $visit) {
    $id=$visit['restaurant_id'];
    if(!isset($ratings[$id])) $ratings[$id]=['date'=>$visit['visit_date'],'scores'=>restaurant_ratings($visit),'assessed_at'=>assessment_time($visit)];
}
$revisits=db()->query('SELECT restaurant_id,revisit,rating_assessed_at,updated_at,published_at FROM visits WHERE status="published" AND visit_date!="" AND visit_date<='.$todaySql.' AND revisit IN ("Ja","Vielleicht","Nein") ORDER BY COALESCE(rating_assessed_at,updated_at,published_at) DESC,visit_date DESC,id DESC')->fetchAll();
$returns=[];$returnTimes=[];
foreach($revisits as $visit) if(!isset($returns[$visit['restaurant_id']])){
    $returns[$visit['restaurant_id']]=$visit['revisit'];$returnTimes[$visit['restaurant_id']]=assessment_time($visit);
}
foreach(db()->query('SELECT * FROM restaurant_retrospective WHERE status="published"')->fetchAll() as $retro){
    $id=$retro['venue_id'];$time=$retro['assessed_at'];$scores=restaurant_ratings($retro);
    if(($scores||$retro['verdict']!=='')&&(!isset($ratings[$id])||$time>=$ratings[$id]['assessed_at']))
        $ratings[$id]=['date'=>null,'scores'=>(object)$scores,'assessed_at'=>$time,'retrospective'=>true,'verdict'=>$retro['verdict']];
    if(in_array($retro['revisit'],['Ja','Vielleicht','Nein'],true)&&(!isset($returnTimes[$id])||$time>=$returnTimes[$id]))
        $returns[$id]=$retro['revisit'];
}
// Do not publish the internal assessment timestamps of dated records.
foreach($ratings as &$rating){
    if(!empty($rating['retrospective']))$rating['assessment_date']=substr($rating['assessed_at'],0,10);
    unset($rating['assessed_at']);
}
unset($rating);
json_output(['reports'=>$rows,'directory'=>$directory,'published'=>$published,'ratings'=>(object)$ratings,'returns'=>(object)$returns]);
