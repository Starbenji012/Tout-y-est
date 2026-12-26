<?php
declare(strict_types=1);

// Lance les tests historiques qui utilisent DB_DATABASE sur une base jetable.
$root = dirname(__DIR__, 2);
$config = require $root . '/Config/database.php';
if (!in_array($config['host'], ['localhost','127.0.0.1','::1'], true)) throw new RuntimeException('Serveur local requis.');
$db = new PDO('mysql:host='.$config['host'].';port='.$config['port'].';charset=utf8mb4', $config['username'], $config['password'], $config['options']);
$name = 'tout_y_est_checkout_suite_' . bin2hex(random_bytes(8));
$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;
$sessionOption = 'session.save_path="' . str_replace('\\', '/', $sessionDirectory) . '"';
if (!mkdir($sessionDirectory,0700)) throw new RuntimeException('Répertoire de sessions impossible');
$db->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
try {
    $db->exec(str_replace('tout_y_est', $name, file_get_contents($root.'/Database/schema.sql')));
    $db->exec("INSERT INTO utilisateur (nom,prenom,email,mot_de_passe,statut,email_verified_at) VALUES ('TEST','Test','test@example.invalid','unused','actif',NOW())");
    $db->exec("INSERT INTO categorie (id_categorie,nom,slug,statut) VALUES (1,'TEST','test','actif')");
    $db->exec("INSERT INTO produit (id_produit,id_categorie,nom,slug,description,statut) VALUES (1,1,'TEST','test','TEST','actif')");
    $db->exec("INSERT INTO variante_produit (id_produit,sku,prix_reference,devise_reference,stock,statut) VALUES (1,'TEST-SUITE',20,'USD',20,'actif')");
    $env = getenv(); $env['DB_DATABASE'] = $name;
    foreach (['CheckoutFoundationTest.php','CheckoutDeliveryTest.php','ConnectedCartStructureTest.php','AuthRegistrationPhoneTest.php','OrderCreationTest.php','CashPaymentTest.php'] as $test) {
        $process = proc_open([PHP_BINARY, '-d', $sessionOption, __DIR__.'/'.$test], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $root, $env);
        if (!is_resource($process)) throw new RuntimeException('Processus impossible');
        fclose($pipes[0]); $stdout=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $exit=proc_close($process); echo $test . ': ' . $stdout . $stderr;
        if ($exit !== 0) throw new RuntimeException('Échec : '.$test);
    }
    foreach (['login','register'] as $mode) {
        $process=proc_open([PHP_BINARY,'-d',$sessionOption,__DIR__.'/BuyNowAuthTest.php',$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root,$env);
        fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        $exit=proc_close($process);echo $stdout.$stderr;
        if($exit!==0)throw new RuntimeException('Échec authentification '.$mode);
    }
    echo "CHECKOUT_ISOLATED_SUITE_OK\n";
} finally {
    if (!preg_match('/^tout_y_est_checkout_suite_[a-f0-9]{16}$/D',$name)) throw new RuntimeException('Nettoyage refusé');
    $db->exec('DROP DATABASE `'.$name.'`');
    foreach (glob($sessionDirectory.DIRECTORY_SEPARATOR.'sess_*') as $sessionFile) unlink($sessionFile);
    rmdir($sessionDirectory);
}
