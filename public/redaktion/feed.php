<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
// Only published visit entries may be shown publicly.
header('Cache-Control: public, max-age=120');
$today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$todaySql=db()->quote($today);
$rows=db()->query('SELECT
    r.id, r.name, r.city, r.cuisine,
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
    GROUP BY r.id,r.name,r.city,r.cuisine
    ORDER BY published_at DESC,visit_date DESC')->fetchAll();
$directory=db()->query('SELECT id,name,city,repeat_confirmed FROM restaurants
    WHERE id LIKE "place-%" OR EXISTS (
      SELECT 1 FROM visits v WHERE v.restaurant_id=restaurants.id AND v.status="published"
        AND v.visit_date!=""
    )
    ORDER BY city COLLATE NOCASE,name COLLATE NOCASE')->fetchAll();
// A public visit with only a date is legitimate, but does not make a featured report.
$published=db()->query('SELECT restaurant_id AS id,COUNT(*) AS visit_count
    FROM visits WHERE status="published" AND visit_date!="" AND visit_date<='.$todaySql.'
    GROUP BY restaurant_id')->fetchAll();
// Only the latest rated, published visit for each restaurant; never expose drafts or notes.
$counts=[];
foreach($published as $visit)$counts[$visit['id']]=(int)$visit['visit_count'];
foreach($directory as &$venue){
    $venue['repeat_visit']=(int)$venue['repeat_confirmed']===1||($counts[$venue['id']]??0)>=2;
    unset($venue['repeat_confirmed']);
}
unset($venue);
$rated=db()->query('SELECT restaurant_id,visit_date,score_food,score_meal,score_drinks,score_service,score_ambience,score_value
    FROM visits WHERE status="published" AND visit_date!="" AND visit_date<='.$todaySql.' AND
    (score_food IS NOT NULL OR score_meal IS NOT NULL OR score_drinks IS NOT NULL OR score_service IS NOT NULL OR score_ambience IS NOT NULL OR score_value IS NOT NULL)
    ORDER BY visit_date DESC,id DESC')->fetchAll();
$ratings=[];
foreach($rated as $visit) {
    $id=$visit['restaurant_id'];
    if(!isset($ratings[$id])) $ratings[$id]=['date'=>$visit['visit_date'],'scores'=>restaurant_ratings($visit)];
}
$revisits=db()->query('SELECT restaurant_id,revisit FROM visits WHERE status="published" AND visit_date!="" AND visit_date<='.$todaySql.' AND revisit IN ("Ja","Vielleicht","Nein") ORDER BY visit_date DESC,id DESC')->fetchAll();
$returns=[];
foreach($revisits as $visit) if(!isset($returns[$visit['restaurant_id']]))$returns[$visit['restaurant_id']]=$visit['revisit'];
json_output(['reports'=>$rows,'directory'=>$directory,'published'=>$published,'ratings'=>(object)$ratings,'returns'=>(object)$returns]);
