<?php
declare(strict_types=1);
namespace NetDiag;
use PDO; use RuntimeException;
final class Database { private static ?PDO $pdo=null; public static function pdo(array $c): PDO { if(self::$pdo) return self::$pdo; $dsn=sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',$c['host'],(int)$c['port'],$c['database'],$c['charset']??'utf8mb4'); try { self::$pdo=new PDO($dsn,$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]); } catch(\Throwable $e){ throw new RuntimeException('Falha ao conectar no banco: '.$e->getMessage()); } return self::$pdo; } }
