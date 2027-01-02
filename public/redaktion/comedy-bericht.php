<?php
declare(strict_types=1);
// Retire the public show diary without deleting any editorial data or breaking old links.
$id=$_GET['id']??'';
$id=is_string($id)?$id:'';
$anchor=preg_match('/^[a-z0-9-]+$/D',$id)?'#'.rawurlencode($id):'';
header('Cache-Control: no-store');
header('Location: ../comedy.html'.$anchor,true,302);
exit;
