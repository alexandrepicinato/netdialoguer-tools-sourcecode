<?php
declare(strict_types=1);
require __DIR__.'/../../src/bootstrap.php';
use NetDiag\Database; use NetDiag\OllamaClient;
try { $dbOk=false;$dbErr=null; try{Database::pdo(app_config('database'))->query('SELECT 1');$dbOk=true;}catch(Throwable $e){$dbErr=$e->getMessage();} $olOk=false;$olErr=null;$models=null; try{$h=(new OllamaClient(app_config('ollama')))->health();$olOk=true;$models=$h['models']??null;}catch(Throwable $e){$olErr=$e->getMessage();} json_response(['ok'=>true,'php'=>PHP_VERSION,'database'=>['ok'=>$dbOk,'error'=>$dbErr],'ollama'=>['ok'=>$olOk,'backend_only'=>true,'optional'=>true,'model'=>app_config('ollama.model'),'error'=>$olErr,'models'=>$models],'features'=>['jobs_db'=>true,'worker'=>true,'ai_optional'=>true,'manual_ai_after_done'=>true,'unit_test'=>true,'host_full'=>true,'port_scan'=>true,'range_scan'=>true,'udp_probe'=>true]]); } catch(Throwable $e){ api_exception_response($e); }
