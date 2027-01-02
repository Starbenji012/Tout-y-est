<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);$config=require $root.'/Config/database.php';
if(($config['database']??'')!=='tout_y_est'||!in_array($config['host']??'', ['localhost','127.0.0.1','::1'],true))throw new RuntimeException('Serveur local requis; aucune base réelle ne sera modifiée.');
$connect=static fn(string $db):PDO=>new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$db.';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$source=new PDO('mysql:host='.$config['host'].';port='.$config['port'].';charset=utf8mb4',$config['username'],$config['password'],$config['options']);
$name='tout_y_est_super_admin_migration_'.bin2hex(random_bytes(8));
try{
    $source->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$db=$connect($name);
    $db->exec('CREATE TABLE utilisateur(id_utilisateur BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, nom VARCHAR(100) NOT NULL, auth_session_version BIGINT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB');
    $db->exec("INSERT INTO utilisateur(nom) VALUES('Avant migration')");
    $db->exec(file_get_contents($root.'/Database/migrations/V1_super_admin_activity.sql'));
    $db->exec(file_get_contents($root.'/Database/migrations/V1_admin_access_suspension.sql'));
    $db->exec(file_get_contents($root.'/Database/migrations/V1_admin_activity_refused.sql'));
    $assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
    $tables=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('admin_invitation','journal_activite_admin')")->fetchAll(PDO::FETCH_COLUMN);
    $assert(count($tables)===2,'Les deux tables de migration sont présentes.');
    $assert((int)$db->query('SELECT COUNT(*) FROM utilisateur WHERE nom=\'Avant migration\'')->fetchColumn()===1,'La ligne existante est préservée.');
    $state=$db->query('SELECT auth_session_version,admin_access_suspended_at,admin_access_version FROM utilisateur WHERE nom=\'Avant migration\'')->fetch();
    $assert((int)$state['auth_session_version']===1&&$state['admin_access_suspended_at']===null&&(int)$state['admin_access_version']===1,'La version Admin est séparée; le compte existant reste non suspendu.');
    $indexes=$db->query("SELECT COUNT(DISTINCT TABLE_NAME,INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('admin_invitation','journal_activite_admin')")->fetchColumn();
    $assert((int)$indexes>=8,'Index uniques et de consultation présents.');
    $constraints=(int)$db->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME IN ('admin_invitation','journal_activite_admin')")->fetchColumn();
    $assert($constraints===3,'Les clés étrangères attendues sont présentes.');
    $db->prepare("INSERT INTO journal_activite_admin(id_auteur,role_auteur,action,type_cible,id_cible,resume,resultat,date_creation_utc) VALUES(1,'admin','admin_access_restored','user',1,'Action refusée en test isolé.','refused',UTC_TIMESTAMP())")->execute();
    $assert((int)$db->query("SELECT COUNT(*) FROM journal_activite_admin WHERE resultat='refused'")->fetchColumn()===1,'La migration autorise un résultat Refusé sans modifier le schéma métier.');
    echo "SuperAdminMigrationTest: OK\n";
}finally{if(isset($db))$db=null;$source->exec('DROP DATABASE IF EXISTS `'.$name.'`');}
