<?php
declare(strict_types=1);
/* MW / Restaurantredaktion. DB and pictures remain server-side, never in GitHub. */
if (PHP_SAPI !== 'cli' && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')
    && (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https')) {
    http_response_code(403);
    exit('Nur über HTTPS erreichbar.');
}
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('mw_redaktion');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/redaktion/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    ini_set('session.use_strict_mode', '1');
    session_start();
}
function db(): PDO {
    static $db = null;
    if ($db instanceof PDO) return $db;
    if (!extension_loaded('pdo_sqlite')) { http_response_code(503); exit('SQLite ist auf dem Server nicht verfügbar.'); }
    $dir = __DIR__ . '/private';
    if (!is_dir($dir) || !is_writable($dir)) { http_response_code(503); exit('Das geschützte Datenverzeichnis ist nicht beschreibbar.'); }
    $db = new PDO('sqlite:' . $dir . '/journal.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    $db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    $db->exec('CREATE TABLE IF NOT EXISTS admin (id INTEGER PRIMARY KEY CHECK(id=1), password_hash TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS attempts (ip TEXT NOT NULL, occurred INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS attempts_time ON attempts(occurred)');
    $db->exec('CREATE TABLE IF NOT EXISTS restaurants (
        id TEXT PRIMARY KEY, name TEXT NOT NULL, city TEXT NOT NULL, address TEXT NOT NULL DEFAULT "",
        website TEXT NOT NULL DEFAULT "", cuisine TEXT NOT NULL DEFAULT "", visit_date TEXT NOT NULL DEFAULT "",
        occasion TEXT NOT NULL DEFAULT "", companions TEXT NOT NULL DEFAULT "", price TEXT NOT NULL DEFAULT "",
        impression TEXT NOT NULL DEFAULT "", food_text TEXT NOT NULL DEFAULT "", ambience_text TEXT NOT NULL DEFAULT "",
        service_text TEXT NOT NULL DEFAULT "", value_text TEXT NOT NULL DEFAULT "", highlights TEXT NOT NULL DEFAULT "",
        shortcomings TEXT NOT NULL DEFAULT "", verdict TEXT NOT NULL DEFAULT "", revisit TEXT NOT NULL DEFAULT "",
        score_food INTEGER, score_ambience INTEGER, score_service INTEGER, score_value INTEGER,
        status TEXT NOT NULL DEFAULT "draft" CHECK(status IN ("draft","published")),
        published_at TEXT, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $db->exec('CREATE TABLE IF NOT EXISTS photos (
        id INTEGER PRIMARY KEY AUTOINCREMENT, restaurant_id TEXT NOT NULL REFERENCES restaurants(id) ON DELETE CASCADE,
        filename TEXT NOT NULL, mime TEXT NOT NULL, caption TEXT NOT NULL DEFAULT "", created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    // Separate venue data from each individual visit. Existing reports are migrated only once.
    $db->exec('CREATE TABLE IF NOT EXISTS visits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        restaurant_id TEXT NOT NULL REFERENCES restaurants(id) ON DELETE CASCADE,
        visit_date TEXT NOT NULL DEFAULT "",
        occasion TEXT NOT NULL DEFAULT "", companions TEXT NOT NULL DEFAULT "", price TEXT NOT NULL DEFAULT "",
        impression TEXT NOT NULL DEFAULT "", food_text TEXT NOT NULL DEFAULT "", ambience_text TEXT NOT NULL DEFAULT "",
        service_text TEXT NOT NULL DEFAULT "", value_text TEXT NOT NULL DEFAULT "", highlights TEXT NOT NULL DEFAULT "",
        shortcomings TEXT NOT NULL DEFAULT "", verdict TEXT NOT NULL DEFAULT "", revisit TEXT NOT NULL DEFAULT "",
        score_food INTEGER, score_ambience INTEGER, score_service INTEGER, score_value INTEGER,
        status TEXT NOT NULL DEFAULT "draft" CHECK(status IN ("draft","published")),
        published_at TEXT, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    // New separate ratings retain the original combined food/drink score unchanged.
    $visitColumns=array_column($db->query('PRAGMA table_info(visits)')->fetchAll(),'name');
    foreach(['score_meal','score_drinks'] as $column) {
        if(!in_array($column,$visitColumns,true)) {
            try {$db->exec('ALTER TABLE visits ADD COLUMN '.$column.' INTEGER');}
            catch(PDOException $e) {
                // A concurrent request may have already added this column.
                if(!in_array($column,array_column($db->query('PRAGMA table_info(visits)')->fetchAll(),'name'),true)) throw $e;
            }
        }
    }
    $db->exec('CREATE INDEX IF NOT EXISTS visits_restaurant ON visits(restaurant_id,visit_date DESC,id DESC)');
    $columns=$db->query('PRAGMA table_info(photos)')->fetchAll();
    if (!in_array('visit_id',array_column($columns,'name'),true)) {
        $db->exec('ALTER TABLE photos ADD COLUMN visit_id INTEGER REFERENCES visits(id) ON DELETE CASCADE');
    }
    // Preserve existing single-visit information, including old attached pictures.
    // The existence of any visit for a restaurant prevents repeated migration.
    $legacy=$db->query('SELECT * FROM restaurants WHERE visit_date!="" OR occasion!="" OR companions!="" OR price!="" OR impression!="" OR food_text!="" OR ambience_text!="" OR service_text!="" OR value_text!="" OR highlights!="" OR shortcomings!="" OR verdict!="" OR revisit!="" OR score_food IS NOT NULL OR score_ambience IS NOT NULL OR score_service IS NOT NULL OR score_value IS NOT NULL OR status="published" OR EXISTS (SELECT 1 FROM photos WHERE photos.restaurant_id=restaurants.id)')->fetchAll();
    $countVisits=$db->prepare('SELECT COUNT(*) FROM visits WHERE restaurant_id=?');
    $migrate=$db->prepare('INSERT INTO visits
        (restaurant_id,visit_date,occasion,companions,price,impression,food_text,ambience_text,service_text,value_text,highlights,shortcomings,verdict,revisit,
        score_food,score_ambience,score_service,score_value,status,published_at,updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach($legacy as $old) {
        $countVisits->execute([$old['id']]);
        if ((int)$countVisits->fetchColumn()>0) continue;
        $keys=['visit_date','occasion','companions','price','impression','food_text','ambience_text','service_text','value_text','highlights','shortcomings','verdict','revisit',
            'score_food','score_ambience','score_service','score_value','status','published_at','updated_at'];
        $migrate->execute(array_merge([$old['id']],array_map(fn($k)=>$old[$k],$keys)));
        $newId=(int)$db->lastInsertId();
        $db->prepare('UPDATE photos SET visit_id=? WHERE restaurant_id=? AND visit_id IS NULL')->execute([$newId,$old['id']]);
    }
    if ((int)$db->query('SELECT count(*) FROM restaurants')->fetchColumn() === 0) {
        $seed = json_decode((string)file_get_contents(__DIR__ . '/seed.json'), true);
        if (is_array($seed)) {
            $stmt = $db->prepare('INSERT OR IGNORE INTO restaurants (id,name,city,address,cuisine,website) VALUES (?,?,?,?,?,?)');
            foreach ($seed as $row) $stmt->execute([
                (string)$row['id'],(string)$row['name'],(string)$row['city'],
                (string)($row['address'] ?? ''),(string)($row['cuisine'] ?? ''),(string)($row['website'] ?? '')
            ]);
        }
    }
    // Import the collector's 23 Hard Rock Cafes into existing installations once.
    // This is a one-time migration, so deleting a restaurant will not resurrect it.
    $db->exec('CREATE TABLE IF NOT EXISTS restaurant_imports (name TEXT PRIMARY KEY, imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $hrcImported=$db->query('SELECT 1 FROM restaurant_imports WHERE name="hrc-2026-11"')->fetchColumn();
    if(!$hrcImported){
        $hrcSeed=json_decode((string)file_get_contents(__DIR__.'/seed.json'),true);
        if(is_array($hrcSeed)){
            $db->beginTransaction();
            try{
                $existsById=$db->prepare('SELECT 1 FROM restaurants WHERE id=?');
                $existsByName=$db->prepare('SELECT 1 FROM restaurants WHERE name=? COLLATE NOCASE AND city=? COLLATE NOCASE LIMIT 1');
                $insertHrc=$db->prepare('INSERT OR IGNORE INTO restaurants(id,name,city,address,cuisine,website) VALUES(?,?,?,?,?,?)');
                foreach($hrcSeed as $row){
                    $id=(string)($row['id']??'');
                    if(!str_starts_with($id,'place-hrc-'))continue;
                    $name=(string)($row['name']??'');
                    $city=(string)($row['city']??'');
                    $existsById->execute([$id]);
                    if($existsById->fetchColumn())continue;
                    // Also avoid duplicating an identical club that was manually entered.
                    $existsByName->execute([$name,$city]);
                    if($existsByName->fetchColumn())continue;
                    $insertHrc->execute([$id,$name,$city,(string)($row['address']??''),
                        (string)($row['cuisine']??''),(string)($row['website']??'')]);
                }
                $db->exec('INSERT INTO restaurant_imports(name) VALUES("hrc-2026-11")');
                $db->commit();
            }catch(Throwable $e){$db->rollBack();throw $e;}
        }
    }
    // Refresh missing venue metadata only. Never replace anything already entered by the editor.
    $seed=json_decode((string)file_get_contents(__DIR__.'/seed.json'),true);
    if(is_array($seed)){
        $add=$db->prepare('UPDATE restaurants SET
            address=CASE WHEN address="" THEN ? ELSE address END,
            website=CASE WHEN website="" THEN ? ELSE website END,
            cuisine=CASE WHEN cuisine="" THEN ? ELSE cuisine END
            WHERE id=?');
        foreach($seed as $row){
            $add->execute([(string)($row['address']??''),(string)($row['website']??''),(string)($row['cuisine']??''),(string)$row['id']]);
        }
    }
    // Owner-approved public ratings from 1 January 2027, imported once.
    // Never publish or copy any existing private draft, notes, images or companions.
    $ratingsImport='ratings-2027-01-01-v1';
    $ratingImportCheck=$db->prepare('SELECT 1 FROM restaurant_imports WHERE name=?');
    $ratingImportCheck->execute([$ratingsImport]);
    if(!$ratingImportCheck->fetchColumn()) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $ratingImportCheck->execute([$ratingsImport]);
            if(!$ratingImportCheck->fetchColumn()) {
                // Scores use half-star units in legacy storage. Only explicitly supplied ratings.
                $initialRatings=[
                    ['own-lisboa-bar-berlin','Lisboa Bar','Berlin','Portugiesisch','2027-01-01',10,10,10,10,8,'Vielleicht',''],
                    ['place-berlin-08','KERB','Berlin','','2026-12-30',10,10,6,6,10,'Ja','Selbstbedienung. Nur Getränke können per App bestellt werden, sofern sie funktioniert.'],
                    ['own-aleppo-supper-club-berlin','Aleppo Supper Club','Berlin','Syrisch','2026-12-23',10,8,6,6,8,'Vielleicht','']
                ];
                $findVenue=$db->prepare('SELECT id FROM restaurants WHERE (id=? OR (name=? COLLATE NOCASE AND city=? COLLATE NOCASE)) ORDER BY CASE WHEN id=? THEN 0 ELSE 1 END');
                $newVenue=$db->prepare('INSERT INTO restaurants(id,name,city,cuisine) VALUES(?,?,?,?)');
                $findVisit=$db->prepare('SELECT id FROM visits WHERE restaurant_id=? AND visit_date=? AND status="published"');
                $newVisit=$db->prepare('INSERT INTO visits(restaurant_id,visit_date,score_meal,score_drinks,score_service,score_ambience,score_value,revisit,verdict,status,published_at) VALUES(?,?,?,?,?,?,?,?,?,"published",CURRENT_TIMESTAMP)');
                $updateVisit=$db->prepare('UPDATE visits SET score_meal=?,score_drinks=?,score_service=?,score_ambience=?,score_value=?,revisit=?,verdict=CASE WHEN verdict="" THEN ? ELSE verdict END,updated_at=CURRENT_TIMESTAMP WHERE id=? AND status="published"');
                foreach($initialRatings as [$preferred,$name,$city,$cuisine,$date,$meal,$drinks,$service,$ambience,$value,$again,$comment]) {
                    $findVenue->execute([$preferred,$name,$city,$preferred]);
                    $venues=$findVenue->fetchAll(PDO::FETCH_COLUMN);
                    if(count($venues)>1) continue; // Ambiguous identity remains for editorial resolution.
                    $id=$venues[0]??$preferred;
                    if(!$venues)$newVenue->execute([$id,$name,$city,$cuisine]);
                    $findVisit->execute([$id,$date]);
                    $matches=$findVisit->fetchAll(PDO::FETCH_COLUMN);
                    if(count($matches)>1)continue;
                    if($matches)$updateVisit->execute([$meal,$drinks,$service,$ambience,$value,$again,$comment,$matches[0]]);
                    else $newVisit->execute([$id,$date,$meal,$drinks,$service,$ambience,$value,$again,$comment]);
                }
                $db->prepare('INSERT INTO restaurant_imports(name) VALUES(?)')->execute([$ratingsImport]);
            }
            $db->exec('COMMIT');
        } catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Comedy shares the same authenticated editorial database, with separate club/show tables.
    $db->exec('CREATE TABLE IF NOT EXISTS comedy_clubs (
        id TEXT PRIMARY KEY, name TEXT NOT NULL, city TEXT NOT NULL DEFAULT "",
        category TEXT NOT NULL DEFAULT "", website TEXT NOT NULL DEFAULT "",
        address TEXT NOT NULL DEFAULT "",
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $db->exec('CREATE TABLE IF NOT EXISTS comedy_shows (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        club_id TEXT NOT NULL REFERENCES comedy_clubs(id) ON DELETE CASCADE,
        show_date TEXT NOT NULL DEFAULT "", title TEXT NOT NULL DEFAULT "",
        comedians TEXT NOT NULL DEFAULT "", notes TEXT NOT NULL DEFAULT "",
        report_text TEXT NOT NULL DEFAULT "",
        status TEXT NOT NULL DEFAULT "draft" CHECK(status IN ("draft","published")),
        published_at TEXT, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    // Optional venue-only scores on each visit; existing visits remain unrated.
    $comedyRatingColumns=[
        'score_location'=>'INTEGER CHECK(score_location BETWEEN 1 AND 5)',
        'score_ambience'=>'INTEGER CHECK(score_ambience BETWEEN 1 AND 5)',
        'score_service'=>'INTEGER CHECK(score_service BETWEEN 1 AND 5)',
        'score_value'=>'INTEGER CHECK(score_value BETWEEN 1 AND 5)',
        'revisit'=>"TEXT NOT NULL DEFAULT '' CHECK(revisit IN ('','Ja','Vielleicht','Nein'))"
    ];
    $comedyColumns=array_column($db->query('PRAGMA table_info(comedy_shows)')->fetchAll(),'name');
    if(array_diff(array_keys($comedyRatingColumns),$comedyColumns)){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $comedyColumns=array_column($db->query('PRAGMA table_info(comedy_shows)')->fetchAll(),'name');
            foreach($comedyRatingColumns as $column=>$definition){
                if(!in_array($column,$comedyColumns,true))$db->exec("ALTER TABLE comedy_shows ADD COLUMN $column $definition");
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    $db->exec('CREATE INDEX IF NOT EXISTS comedy_shows_club ON comedy_shows(club_id,show_date DESC,id DESC)');
    // First-time-only seed. Deleting a club must not resurrect it on later requests.
    $db->exec('CREATE TABLE IF NOT EXISTS comedy_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $alreadySeeded=$db->query('SELECT 1 FROM comedy_meta WHERE key="initial_seed"')->fetchColumn();
    if(!$alreadySeeded){
        $comedySeed=json_decode((string)file_get_contents(__DIR__.'/comedy-seed.json'),true);
        if(is_array($comedySeed)){
            $db->beginTransaction();
            try{
                $addClub=$db->prepare('INSERT OR IGNORE INTO comedy_clubs(id,name,city,category) VALUES(?,?,?,?)');
                foreach($comedySeed as $row){
                    $addClub->execute([(string)$row['id'],(string)$row['name'],
                        (string)($row['city']??''),(string)($row['category']??'')]);
                }
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES("initial_seed","2026-11-20")')->execute();
                $db->commit();
            }catch(Throwable $e){$db->rollBack();throw $e;}
        }
    }
    // One-time addition to existing databases, without overwriting manually edited clubs.
    $clubImportKey='club-suess-war-gestern-2026-12';
    $checkClubImport=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');
    $checkClubImport->execute([$clubImportKey]);
    if(!$checkClubImport->fetchColumn()){
        $checkClubImport->closeCursor();
        $db->beginTransaction();
        try{
            $addNewClub=$db->prepare("INSERT OR IGNORE INTO comedy_clubs(id,name,city,category)
                SELECT ?,?,?,?
                WHERE NOT EXISTS (SELECT 1 FROM comedy_meta WHERE key=?)
                  AND NOT EXISTS (
                    SELECT 1 FROM comedy_clubs
                    WHERE city=? COLLATE NOCASE
                      AND replace(replace(replace(replace(lower(replace(name,'Ü','ü')),'ß','ss'),'.',''),' ',''),'ü','ue')=?
                  )");
            $addNewClub->execute(['comedy-suess-war-gestern','Süss. War gestern.','Berlin','Clubs & kleine Bühnen',$clubImportKey,'Berlin','suesswargestern']);
            $db->prepare('INSERT OR IGNORE INTO comedy_meta(key,value) VALUES(?,?)')->execute([$clubImportKey,'2026-12-27']);
            $db->commit();
        }catch(Throwable $e){$db->rollBack();throw $e;}
    }
    // One-time publication of Micha's confirmed 30 December Pink Room venue rating.
    $pinkImport='pink-room-rating-2026-12-30';
    $checkPink=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');
    $checkPink->execute([$pinkImport]);
    if(!$checkPink->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try {
            $checkPink->execute([$pinkImport]);
            if(!$checkPink->fetchColumn()){
                $club='comedy-kerb-foodhall-pink-room';
                $clubExists=$db->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');
                $clubExists->execute([$club]);
                if($clubExists->fetchColumn()){
                    $find=$db->prepare('SELECT id FROM comedy_shows WHERE club_id=? AND show_date=? AND status="published"');
                    $find->execute([$club,'2026-12-30']);
                    $shows=$find->fetchAll(PDO::FETCH_COLUMN);
                    if(count($shows)===1){
                        $db->prepare('UPDATE comedy_shows SET score_location=3,score_ambience=3,score_service=3,score_value=4,revisit="Ja",updated_at=CURRENT_TIMESTAMP WHERE id=? AND status="published"')->execute([$shows[0]]);
                    }elseif(!$shows){
                        // This rating-only show never republishes any existing private draft.
                        $db->prepare('INSERT INTO comedy_shows(club_id,show_date,title,score_location,score_ambience,score_service,score_value,revisit,status,published_at) VALUES(?,?,?,3,3,3,4,"Ja","published",CURRENT_TIMESTAMP)')->execute([$club,'2026-12-30','Laugh on Tap']);
                    }
                }
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES(?,?)')->execute([$pinkImport,'2027-01-01']);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Second small batch of owner-approved public ratings, never importing private text.
    $venueBatch='venues-2027-01-01-v2';
    $checkVenueBatch=$db->prepare('SELECT 1 FROM restaurant_imports WHERE name=?');
    $checkVenueBatch->execute([$venueBatch]);
    if(!$checkVenueBatch->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try {
            $checkVenueBatch->execute([$venueBatch]);
            if(!$checkVenueBatch->fetchColumn()){
                $findVenue=$db->prepare('SELECT id FROM restaurants WHERE id=? OR (name=? COLLATE NOCASE AND city=? COLLATE NOCASE)');
                $findVenue->execute(['own-hops-barley-berlin','Hops & Barley','Berlin']);
                $venues=$findVenue->fetchAll(PDO::FETCH_COLUMN);
                if(count($venues)<=1){
                    $id=$venues[0]??'own-hops-barley-berlin';
                    if(!$venues)$db->prepare('INSERT INTO restaurants(id,name,city,cuisine) VALUES(?,?,?,?)')->execute([$id,'Hops & Barley','Berlin','Brauhaus']);
                    $find=$db->prepare('SELECT id FROM visits WHERE restaurant_id=? AND visit_date=? AND status="published"');
                    $find->execute([$id,'2026-12-23']);
                    $matches=$find->fetchAll(PDO::FETCH_COLUMN);
                    if(count($matches)===1){
                        $db->prepare('UPDATE visits SET score_drinks=10,score_service=8,score_ambience=8,score_value=8,revisit="Ja",updated_at=CURRENT_TIMESTAMP WHERE id=? AND status="published"')->execute([$matches[0]]);
                    }elseif(!$matches){
                        $db->prepare('INSERT INTO visits(restaurant_id,visit_date,score_drinks,score_service,score_ambience,score_value,revisit,status,published_at) VALUES(?,?,10,8,8,8,"Ja","published",CURRENT_TIMESTAMP)')->execute([$id,'2026-12-23']);
                    }
                }
                $club='comedy-the-floating-lounge';
                $clubExists=$db->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');$clubExists->execute([$club]);
                if($clubExists->fetchColumn()){
                    $findShow=$db->prepare('SELECT id FROM comedy_shows WHERE club_id=? AND show_date=? AND status="published"');
                    $findShow->execute([$club,'2026-12-28']);$shows=$findShow->fetchAll(PDO::FETCH_COLUMN);
                    if(count($shows)===1){
                        $db->prepare('UPDATE comedy_shows SET score_location=4,score_ambience=4,score_service=3,score_value=4,revisit="Ja",updated_at=CURRENT_TIMESTAMP WHERE id=? AND status="published"')->execute([$shows[0]]);
                    }elseif(!$shows){
                        $db->prepare('INSERT INTO comedy_shows(club_id,show_date,title,score_location,score_ambience,score_service,score_value,revisit,status,published_at) VALUES(?,?,?,4,4,3,4,"Ja","published",CURRENT_TIMESTAMP)')->execute([$club,'2026-12-28','Laughing Spree']);
                    }
                }
                $db->prepare('INSERT INTO restaurant_imports(name) VALUES(?)')->execute([$venueBatch]);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Venue-wide historical repeat confirmation; independent of a visit's return preference.
    foreach(['restaurants','comedy_clubs'] as $table){
        if(!in_array('repeat_confirmed',array_column($db->query("PRAGMA table_info($table)")->fetchAll(),'name'),true)){
            $db->exec('BEGIN IMMEDIATE');
            try{
                if(!in_array('repeat_confirmed',array_column($db->query("PRAGMA table_info($table)")->fetchAll(),'name'),true))
                    $db->exec("ALTER TABLE $table ADD COLUMN repeat_confirmed INTEGER CHECK(repeat_confirmed IN (0,1))");
                $db->exec('COMMIT');
            }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
        }
    }
    // Owner-confirmed historical repeats, once, after all venue imports. No new visits/dates.
    $repeatImport='restaurant-repeat-confirmed-2027-01-01-v1';
    $checkRepeat=$db->prepare('SELECT 1 FROM restaurant_imports WHERE name=?');
    $checkRepeat->execute([$repeatImport]);
    if(!$checkRepeat->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkRepeat->execute([$repeatImport]);
            if(!$checkRepeat->fetchColumn()){
                $findRepeat=$db->prepare('SELECT id FROM restaurants WHERE id=? OR (name=? COLLATE NOCASE AND city=? COLLATE NOCASE)');
                $setRepeat=$db->prepare('UPDATE restaurants SET repeat_confirmed=? WHERE id=? AND repeat_confirmed IS NULL');
                foreach([
                    ['own-lisboa-bar-berlin','Lisboa Bar','Berlin',0],
                    ['place-berlin-08','KERB','Berlin',1],
                    ['own-aleppo-supper-club-berlin','Aleppo Supper Club','Berlin',0],
                    ['own-hops-barley-berlin','Hops & Barley','Berlin',1]
                ] as [$preferred,$name,$city,$repeat]){
                    $findRepeat->execute([$preferred,$name,$city]);
                    $matches=$findRepeat->fetchAll(PDO::FETCH_COLUMN);
                    if(count($matches)===1)$setRepeat->execute([$repeat,$matches[0]]);
                }
                $db->prepare('INSERT INTO restaurant_imports(name) VALUES(?)')->execute([$repeatImport]);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    $comedyRepeatImport='comedy-repeat-confirmed-2027-01-01-v1';
    $checkComedyRepeat=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');
    $checkComedyRepeat->execute([$comedyRepeatImport]);
    if(!$checkComedyRepeat->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkComedyRepeat->execute([$comedyRepeatImport]);
            if(!$checkComedyRepeat->fetchColumn()){
                $setComedyRepeat=$db->prepare('UPDATE comedy_clubs SET repeat_confirmed=1 WHERE id=? AND repeat_confirmed IS NULL');
                foreach(['comedy-kerb-foodhall-pink-room','comedy-the-floating-lounge'] as $clubId)
                    $setComedyRepeat->execute([$clubId]);
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES(?,?)')->execute([$comedyRepeatImport,'2027-01-01']);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Owner-approved Tati venue rating; dated attendance is confirmed in the 2026 diary.
    $tatiImport='tati-rating-2026-12-26';
    $checkTati=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');
    $checkTati->execute([$tatiImport]);
    if(!$checkTati->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkTati->execute([$tatiImport]);
            if(!$checkTati->fetchColumn()){
                $club='comedy-tati-goes-underground';
                $clubExists=$db->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');
                $clubExists->execute([$club]);
                if($clubExists->fetchColumn()){
                    $db->prepare('UPDATE comedy_clubs SET repeat_confirmed=1 WHERE id=?')->execute([$club]);
                    $find=$db->prepare('SELECT id FROM comedy_shows WHERE club_id=? AND show_date=? AND status="published" ORDER BY id DESC');
                    $find->execute([$club,'2026-12-26']);$shows=$find->fetchAll(PDO::FETCH_COLUMN);
                    if($shows){
                        // This is a venue rating; use the last published show of the date.
                        $db->prepare('UPDATE comedy_shows SET score_location=4,score_ambience=5,score_service=5,score_value=4,revisit="Ja",updated_at=CURRENT_TIMESTAMP WHERE id=? AND status="published"')->execute([$shows[0]]);
                    }else{
                        $db->prepare('INSERT INTO comedy_shows(club_id,show_date,score_location,score_ambience,score_service,score_value,revisit,status,published_at) VALUES(?,?,4,5,5,4,"Ja","published",CURRENT_TIMESTAMP)')->execute([$club,'2026-12-26']);
                    }
                }
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES(?,?)')->execute([$tatiImport,'2027-01-01']);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Retrospective ratings are assessments of a venue, not invented dated visits.
    $db->exec('CREATE TABLE IF NOT EXISTS restaurant_retrospective (
        venue_id TEXT PRIMARY KEY REFERENCES restaurants(id) ON DELETE CASCADE,
        assessed_at TEXT NOT NULL, score_meal INTEGER CHECK(score_meal IN (2,4,6,8,10)),
        score_drinks INTEGER CHECK(score_drinks IN (2,4,6,8,10)),
        score_service INTEGER CHECK(score_service IN (2,4,6,8,10)),
        score_ambience INTEGER CHECK(score_ambience IN (2,4,6,8,10)),
        score_value INTEGER CHECK(score_value IN (2,4,6,8,10)),
        revisit TEXT NOT NULL DEFAULT "", verdict TEXT NOT NULL DEFAULT "",
        status TEXT NOT NULL DEFAULT "draft" CHECK(status IN ("draft","published")))');
    $db->exec('CREATE TABLE IF NOT EXISTS comedy_retrospective (
        venue_id TEXT PRIMARY KEY REFERENCES comedy_clubs(id) ON DELETE CASCADE,
        assessed_at TEXT NOT NULL, score_location INTEGER CHECK(score_location BETWEEN 1 AND 5),
        score_ambience INTEGER CHECK(score_ambience BETWEEN 1 AND 5),
        score_service INTEGER CHECK(score_service BETWEEN 1 AND 5),
        score_value INTEGER CHECK(score_value BETWEEN 1 AND 5),
        revisit TEXT NOT NULL DEFAULT "", verdict TEXT NOT NULL DEFAULT "",
        status TEXT NOT NULL DEFAULT "draft" CHECK(status IN ("draft","published")))');
    // Keep an explicit assessment time separate from later unrelated edits.
    foreach(['visits','comedy_shows'] as $table){
        if(!in_array('rating_assessed_at',array_column($db->query("PRAGMA table_info($table)")->fetchAll(),'name'),true)){
            $db->exec('BEGIN IMMEDIATE');
            try{
                if(!in_array('rating_assessed_at',array_column($db->query("PRAGMA table_info($table)")->fetchAll(),'name'),true))
                    $db->exec("ALTER TABLE $table ADD COLUMN rating_assessed_at TEXT");
                $db->exec('COMMIT');
            }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
        }
    }
    // Owner-approved retrospective review, assessed 2027-01-01. No date of visit was supplied.
    $dueImport='due-fratelli-retrospective-2027-01-01-v1';
    $checkDue=$db->prepare('SELECT 1 FROM restaurant_imports WHERE name=?');$checkDue->execute([$dueImport]);
    if(!$checkDue->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkDue->execute([$dueImport]);
            if(!$checkDue->fetchColumn()){
                $preferred='own-due-fratelli-neuenhagen';$name='Due Fratelli';$city='Neuenhagen';
                $findDue=$db->prepare('SELECT id FROM restaurants WHERE id=? OR (name=? COLLATE NOCASE AND city IN ("Neuenhagen","Neuenhagen bei Berlin") COLLATE NOCASE)');
                $findDue->execute([$preferred,$name]);$matches=$findDue->fetchAll(PDO::FETCH_COLUMN);
                if(count($matches)<=1){
                    $id=$matches[0]??$preferred;
                    if(!$matches)$db->prepare('INSERT INTO restaurants(id,name,city) VALUES(?,?,?)')->execute([$id,$name,$city]);
                    $db->prepare('UPDATE restaurants SET repeat_confirmed=1 WHERE id=?')->execute([$id]);
                    // This is a separate new public assessment; never publish an existing private row.
                    $db->prepare('INSERT OR IGNORE INTO restaurant_retrospective(venue_id,assessed_at,score_meal,score_drinks,score_service,score_ambience,score_value,revisit,status)
                        VALUES(?, ?, 8, 8, 8, 8, 10, "Ja", "published")')->execute([$id,'2027-01-01 18:51:59']);
                }
                $db->prepare('INSERT INTO restaurant_imports(name) VALUES(?)')->execute([$dueImport]);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Owner identified the Covent Garden branch and two distinct Berlin street-food markets.
    $marketImport='restaurant-specific-venues-2027-01-02-v1';
    $checkMarkets=$db->prepare('SELECT 1 FROM restaurant_imports WHERE name=?');
    $checkMarkets->execute([$marketImport]);
    if(!$checkMarkets->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkMarkets->execute([$marketImport]);
            if(!$checkMarkets->fetchColumn()){
                $db->prepare("UPDATE restaurants SET name=CASE WHEN name='Flat Iron' THEN 'Flat Iron Covent Garden' ELSE name END,
                    address=CASE WHEN address='' THEN ? ELSE address END,
                    website=CASE WHEN website='' OR website='https://flatironsteak.co.uk/' THEN ? ELSE website END WHERE id=?")
                    ->execute(['17–18 Henrietta Street, London WC2E 8QH, United Kingdom','https://flatironsteak.co.uk/restaurant/covent-garden/','place-london-02']);
                $renameMarket=$db->prepare("UPDATE restaurants SET name=?, address=?, cuisine=?, website=? WHERE id=?
                    AND name='diverse Streetfood Märkte' AND address='' AND website='' AND cuisine=''
                    AND NOT EXISTS(SELECT 1 FROM visits WHERE restaurant_id=restaurants.id)
                    AND NOT EXISTS(SELECT 1 FROM restaurant_retrospective WHERE venue_id=restaurants.id)
                    AND NOT EXISTS(SELECT 1 FROM photos WHERE restaurant_id=restaurants.id)");
                $renameMarket->execute(['Street Food auf Achse – Kulturbrauerei','Schönhauser Allee 36–39, 10435 Berlin','Streetfood-Markt','https://streetfoodaufachse.de/','place-berlin-18']);
                $addMarket=$db->prepare('INSERT OR IGNORE INTO restaurants(id,name,city,address,cuisine,website)
                    SELECT ?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM restaurants WHERE name=? COLLATE NOCASE AND city=?)');
                $marketRows=[
                    ['place-berlin-streetfood-auf-achse','Street Food auf Achse – Kulturbrauerei','Berlin','Schönhauser Allee 36–39, 10435 Berlin','Streetfood-Markt','https://streetfoodaufachse.de/'],
                    ['place-berlin-bites-bikes','Bites & Bikes – Gleisdreieck','Berlin','Luckenwalder Straße 6b, 10963 Berlin','Streetfood-Festival','https://bitesnbikes.com/']
                ];
                foreach($marketRows as $row)$addMarket->execute(array_merge($row,[$row[1],$row[2]]));
                $db->prepare('INSERT INTO restaurant_imports(name) VALUES(?)')->execute([$marketImport]);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Expand known address placeholders once, without overwriting an editor's independent address.
    $addressesImport='restaurant-addresses-2027-01-02-v1';
    $checkAddresses=$db->prepare('SELECT 1 FROM restaurant_imports WHERE name=?');$checkAddresses->execute([$addressesImport]);
    if(!$checkAddresses->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkAddresses->execute([$addressesImport]);
            if(!$checkAddresses->fetchColumn()){
                $setAddress=$db->prepare("UPDATE restaurants SET address=? WHERE id=? AND (address='' OR address=?)");
                foreach([
                    ['place-hrc-rom','Via Vittorio Veneto','Via Vittorio Veneto 62A/B, 00187 Roma, Italia'],
                    ['place-hrc-london-original','Old Park Lane','150 Old Park Lane, London W1K 1QZ, UK'],
                    ['place-hrc-london-piccadilly','Piccadilly Circus','Criterion Building, 225–229 Piccadilly, London W1J 9HR, UK'],
                    ['place-hrc-dublin','Fleet Street · Temple Bar','12 Fleet Street, Temple Bar, Dublin D02 NW56, Ireland'],
                    ['place-hrc-amsterdam','Max Euweplein · am Wasser','Max Euweplein 57–61, 1017 MA Amsterdam, Nederland'],
                    ['place-hrc-koln','Gürzenichstraße','Gürzenichstraße 8, 50667 Köln'],
                    ['place-hrc-barcelona','Plaça de Catalunya','Plaça de Catalunya 21, 08002 Barcelona, España'],
                    ['place-hrc-prag','Haus V. J. Rott','Malé náměstí 3, 110 00 Praha 1, Česko'],
                    ['place-hrc-wien','Rotenturmstraße','Rotenturmstraße 25, 1010 Wien, Österreich'],
                    ['place-hrc-lissabon','Ehemaliges Cinema Condes','Avenida da Liberdade 2, 1250-144 Lisboa, Portugal'],
                    ['place-hrc-brussel','Grand-Place','Grand-Place 12A, 1000 Bruxelles, Belgique'],
                    ['place-hrc-budapest','Vörösmarty tér','Deák Ferenc utca 3–5, 1051 Budapest, Magyarország'],
                    ['place-hrc-hamburg','Landungsbrücken','Bei den St. Pauli Landungsbrücken 5, 20359 Hamburg'],
                    ['place-hrc-warschau','Złote Tarasy','Złota 59, 00-120 Warszawa, Polska'],
                    ['place-hrc-paris','Boulevard Montmartre','14 Boulevard Montmartre, 75009 Paris, France'],
                    ['place-hrc-athen','Adrianou, Monastiraki','Adrianou 52, 10555 Athens, Greece'],
                    ['place-hrc-valencia','Avenida del Marqués de Sotelo','Avenida del Marqués de Sotelo 6, 46002 València, España'],
                    ['place-hrc-munchen','Platzl','Platzl 1, 80331 München'],
                    ['place-hrc-innsbruck','Altstadt · Erker','Maria-Theresien-Straße 16, 6020 Innsbruck, Österreich'],
                    ['place-hrc-breslau','Marktplatz','Rynek 25, 50-101 Wrocław, Polska'],
                    ['place-hrc-berlin','Kurfürstendamm','Kurfürstendamm 224, 10719 Berlin'],
                    ['place-hrc-porto','Rua do Almada','Rua do Almada 120, 4050-031 Porto, Portugal'],
                    ['place-hrc-stockholm','Sveavägen','Sveavägen 75, 113 50 Stockholm, Sverige'],
                    ['own-lisboa-bar-berlin','','Krossener Straße 20, 10245 Berlin'],
                    ['own-hops-barley-berlin','','Wühlischstraße 22–23, 10245 Berlin'],
                    ['own-aleppo-supper-club-berlin','','Wühlischstraße 21, 10245 Berlin'],
                    ['own-due-fratelli-neuenhagen','','Hildesheimer Straße 11/13, 15366 Neuenhagen bei Berlin']
                ] as [$id,$oldAddress,$address])$setAddress->execute([$address,$id,$oldAddress]);
                $db->prepare('INSERT INTO restaurant_imports(name) VALUES(?)')->execute([$addressesImport]);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Owner's three new retrospective venue assessments; not fictional visit dates.
    $clubAssessments='comedy-retrospective-2027-01-02-v1';
    $checkAssessments=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');$checkAssessments->execute([$clubAssessments]);
    if(!$checkAssessments->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkAssessments->execute([$clubAssessments]);
            if(!$checkAssessments->fetchColumn()){
                $clubExists=$db->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');
                $repeat=$db->prepare('UPDATE comedy_clubs SET repeat_confirmed=1 WHERE id=? AND repeat_confirmed IS NULL');
                $addRating=$db->prepare('INSERT OR IGNORE INTO comedy_retrospective(venue_id,assessed_at,score_location,score_ambience,score_service,score_value,revisit,status) VALUES(?,?,?,?,?,?,"Ja","published")');
                foreach([
                    ['comedy-bar92','2027-01-02 09:53:19',5,5,5,4],
                    ['comedy-quatsch-comedy-club','2027-01-02 10:00:12',5,5,5,4],
                    ['comedy-gore-comedy-club','2027-01-02 10:00:02',4,5,4,4]
                ] as $rating){
                    $clubExists->execute([$rating[0]]);if(!$clubExists->fetchColumn())continue;
                    $repeat->execute([$rating[0]]);$addRating->execute($rating);
                }
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES(?,?)')->execute([$clubAssessments,'2027-01-02']);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Owner's two additional retrospective venue assessments; not fictional visit dates.
    $clubAssessments='comedy-retrospective-2027-01-02-v2';
    $checkAssessments=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');$checkAssessments->execute([$clubAssessments]);
    if(!$checkAssessments->fetchColumn()){
        $db->exec('BEGIN IMMEDIATE');
        try{
            $checkAssessments->execute([$clubAssessments]);
            if(!$checkAssessments->fetchColumn()){
                $clubExists=$db->prepare('SELECT 1 FROM comedy_clubs WHERE id=?');
                $repeat=$db->prepare('UPDATE comedy_clubs SET repeat_confirmed=1 WHERE id=? AND repeat_confirmed IS NULL');
                $addRating=$db->prepare('INSERT OR IGNORE INTO comedy_retrospective(venue_id,assessed_at,score_location,score_ambience,score_service,score_value,revisit,status) VALUES(?,?,?,?,?,?,"Ja","published")');
                foreach([
                    ['comedy-the-wall-comedy-club','2027-01-02 10:29:14',3,4,4,4],
                    ['comedy-mad-monkey-room','2027-01-02 10:30:04',4,5,4,5]
                ] as $rating){
                    $clubExists->execute([$rating[0]]);if(!$clubExists->fetchColumn())continue;
                    $repeat->execute([$rating[0]]);$addRating->execute($rating);
                }
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES(?,?)')->execute([$clubAssessments,'2027-01-02']);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    // Address-only migration: retain user edits and never resurrect removed clubs.
    $clubAddresses='comedy-addresses-2027-01-02-v1';
    $addressCheck=$db->prepare('SELECT 1 FROM comedy_meta WHERE key=?');
    $addressCheck->execute([$clubAddresses]);
    if(!$addressCheck->fetchColumn() || !in_array('address',array_column($db->query('PRAGMA table_info(comedy_clubs)')->fetchAll(),'name'),true)){
        $db->exec('BEGIN IMMEDIATE');
        try{
            if(!in_array('address',array_column($db->query('PRAGMA table_info(comedy_clubs)')->fetchAll(),'name'),true))
                $db->exec("ALTER TABLE comedy_clubs ADD COLUMN address TEXT NOT NULL DEFAULT ''");
            $addressCheck->execute([$clubAddresses]);
            if(!$addressCheck->fetchColumn()){
                $seedAddresses=json_decode(file_get_contents(__DIR__.'/comedy-seed.json'),true,512,JSON_THROW_ON_ERROR);
                $updateAddress=$db->prepare("UPDATE comedy_clubs SET address=? WHERE id=? AND address=''");
                foreach($seedAddresses as $entry)if(!empty($entry['address']))$updateAddress->execute([$entry['address'],$entry['id']]);
                $db->prepare('INSERT INTO comedy_meta(key,value) VALUES(?,?)')->execute([$clubAddresses,'2027-01-02']);
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    return $db;
}
function esc(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function admins_exist(): bool { return (bool)db()->query('SELECT 1 FROM admin WHERE id=1')->fetchColumn(); }
function authenticated(): bool {
    if (empty($_SESSION['admin']) || empty($_SESSION['active_at'])) return false;
    if (time() - (int)$_SESSION['active_at'] > 21600) { unset($_SESSION['admin'], $_SESSION['active_at']); return false; }
    $_SESSION['active_at'] = time(); return true;
}
function guard(): void {
    if (!authenticated()) { header('Location: index.php'); exit; }
}
function csrf(): string {
    if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Ungültige Anfrage.'); }
}
function redirect(string $target): never { header('Location: ' . $target, true, 303); exit; }
function blocked(): bool {
    $ip = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $stmt = db()->prepare('SELECT count(*) FROM attempts WHERE ip=? AND occurred>?');
    $stmt->execute([$ip, time()-900]);
    return (int)$stmt->fetchColumn() >= 6;
}
function register_failure(): void {
    $ip = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $pdo = db();
    $pdo->prepare('INSERT INTO attempts(ip,occurred) VALUES(?,?)')->execute([$ip,time()]);
    $pdo->prepare('DELETE FROM attempts WHERE occurred<?')->execute([time()-900]);
}
function clear_failures(): void {
    db()->prepare('DELETE FROM attempts WHERE ip=?')->execute([hash('sha256',(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'))]);
}
function rating($v): ?int {
    if ($v === '' || $v === null || $v === 'na') return null;
    if (!is_string($v) && !is_int($v)) return null;
    if (!preg_match('/^(10|[0-9])$/', (string)$v)) return null;
    return (int)$v;
}
// The database retains the established 0–10 units (one unit = half a star).
function restaurant_rating_labels(): array {
    return ['score_meal'=>'Essen','score_drinks'=>'Getränke','score_service'=>'Service','score_ambience'=>'Ambiente','score_value'=>'Preis-Leistung'];
}
function restaurant_ratings(array $visit): array {
    $result=[];
    foreach(restaurant_rating_labels() as $key=>$label) {
        if(isset($visit[$key])) $result[$key]=(int)$visit[$key]/2;
    }
    // Never invent separate meal or drink marks from an older combined rating.
    if(!isset($result['score_meal']) && !isset($result['score_drinks']) && isset($visit['score_food'])) {
        $result=['score_food'=>(int)$visit['score_food']/2]+$result;
    }
    return $result;
}
// For pre-existing assessments without a dedicated timestamp, the last saved record is the best available evidence.
function assessment_time(array $row): string {
    return (string)($row['rating_assessed_at']??$row['updated_at']??$row['published_at']??'');
}
function next_assessment_time(array $existing,array $submitted,array $keys): ?string {
    foreach($keys as $key){
        if((string)($existing[$key]??'')!==(string)($submitted[$key]??''))return gmdate('Y-m-d H:i:s');
    }
    return assessment_time($existing)?:null;
}
function retrospective_labels(bool $comedy): array {
    return $comedy?['score_location'=>'Location','score_ambience'=>'Atmosphäre','score_service'=>'Service','score_value'=>'Preis-Leistung']:restaurant_rating_labels();
}
function retrospective_rating(bool $comedy,string $id): array {
    $table=$comedy?'comedy_retrospective':'restaurant_retrospective';
    $stmt=db()->prepare("SELECT * FROM $table WHERE venue_id=?");$stmt->execute([$id]);
    return $stmt->fetch()?:[];
}
function retrospective_revision(array $row): string {
    return hash('sha256',json_encode($row,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR));
}
function save_retrospective_rating(bool $comedy,string $id,array $post): ?string {
    $table=$comedy?'comedy_retrospective':'restaurant_retrospective';
    $data=[];$allowed=$comedy?['1','2','3','4','5']:['2','4','6','8','10'];
    foreach(retrospective_labels($comedy) as $key=>$label){
        if(!array_key_exists($key,$post))return 'Das Formular ist unvollständig. Bitte neu laden.';
        $value=$post[$key];
        if($value!==''&&!in_array($value,$allowed,true))return 'Bitte eine Sternzahl von 1 bis 5 wählen.';
        $data[$key]=$value===''?null:(int)$value;
    }
    if(!array_key_exists('revisit',$post)||!array_key_exists('verdict',$post)||!in_array($post['status']??null,['draft','published'],true))return 'Das Formular ist unvollständig. Bitte neu laden.';
    $again=$post['revisit'];
    if(!in_array($again,['','Ja','Vielleicht','Nein'],true))return 'Ungültige Angabe zum Wiederkommen.';
    $data['revisit']=$again;
    $data['verdict']=mb_substr(trim((string)($post['verdict']??'')),0,12000);
    $status=($post['status']??'draft')==='published'?'published':'draft';
    if($status==='published'&&!array_filter($data,fn($v)=>$v!==null&&$v!==''))return 'Bitte zuerst eine Bewertung eingeben.';
    db()->exec('BEGIN IMMEDIATE');
    try{
        $previous=retrospective_rating($comedy,$id);
        $revision=$post['expected_revision']??null;
        if(!is_string($revision)||!hash_equals(retrospective_revision($previous),$revision)){
            db()->exec('ROLLBACK');
            return 'Diese Bewertung wurde inzwischen geändert. Bitte neu laden, bevor du sie speicherst.';
        }
        $changed=!$previous;
        foreach($data as $key=>$value)if((string)($previous[$key]??'')!==(string)$value)$changed=true;
        $data['assessed_at']=$changed?gmdate('Y-m-d H:i:s'):(string)$previous['assessed_at'];
        $data['status']=$status;
        $keys=array_keys($data);$columns=implode(',',$keys);$placeholders=implode(',',array_fill(0,count($keys)+1,'?'));
        $updates=implode(',',array_map(fn($k)=>"$k=excluded.$k",$keys));
        db()->prepare("INSERT INTO $table(venue_id,$columns) VALUES($placeholders) ON CONFLICT(venue_id) DO UPDATE SET $updates")
            ->execute(array_merge([$id],array_values($data)));
        db()->exec('COMMIT');
    }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    return null;
}
function retrospective_form(bool $comedy,string $id): void {
    $v=retrospective_rating($comedy,$id);$factor=$comedy?1:2;
    echo '<form method="post" class="editor-form"><input type="hidden" name="csrf" value="'.esc(csrf()).'"><input type="hidden" name="action" value="save_retrospective"><input type="hidden" name="expected_revision" value="'.esc(retrospective_revision($v)).'"><input type="hidden" name="'.($comedy?'club_id':'id').'" value="'.esc($id).'"><fieldset><legend>Rückblickende Bewertung (Besuchsdatum unbekannt)</legend><p class="help">Bewertung älterer Besuche ohne genaues Datum. Nur der Bewertungszeitpunkt wird gespeichert; es wird kein Besuch gezählt oder angelegt.</p><div class="two">';
    foreach(retrospective_labels($comedy) as $key=>$label){
        echo '<label class="field"><span>'.esc($label).'</span><select name="'.esc($key).'"><option value="">Nicht bewertet</option>';
        for($n=1;$n<=5;$n++)echo '<option value="'.($n*$factor).'"'.(isset($v[$key])&&(int)$v[$key]===$n*$factor?' selected':'').'>'.$n.' / 5 ★</option>';
        echo '</select></label>';
    }
    echo '</div><label class="field"><span>Würde ich wiederkommen?</span><select name="revisit"><option value="">Noch offen</option>';
    foreach(['Ja','Vielleicht','Nein'] as $answer)echo '<option'.(($v['revisit']??'')===$answer?' selected':'').'>'.$answer.'</option>';
    echo '</select></label><label class="field"><span>Kurzes Fazit (optional)</span><textarea name="verdict" rows="3" maxlength="12000">'.esc($v['verdict']??'').'</textarea></label><label class="field"><span>Sichtbarkeit</span><select name="status"><option value="draft"'.(($v['status']??'draft')==='draft'?' selected':'').'>Privat</option><option value="published"'.(($v['status']??'draft')==='published'?' selected':'').'>Öffentlich (Bewertung ohne Besuchsdatum)</option></select></label><button class="primary">Rückblick speichern</button></fieldset></form>';
}
function json_output(array $data): never {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
