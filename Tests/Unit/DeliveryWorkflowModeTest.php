<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
require_once $root.'/App/services/DeliveryWorkflowMode.php';
$assert=static function(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);};
$mode=new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::MANUAL);
$assert($mode->isManual()&&!$mode->usesCouriers(),'Mode manuel explicite');
$mode=new App\Services\DeliveryWorkflowMode(App\Services\DeliveryWorkflowMode::COURIER);
$assert(!$mode->isManual()&&$mode->usesCouriers(),'Retour au workflow livreur explicite');

$previous=getenv('DELIVERY_WORKFLOW_MODE');
try {
    putenv('DELIVERY_WORKFLOW_MODE=manual');$config=require $root.'/Config/app.php';
    $assert($config['delivery_workflow_mode']==='manual','Configuration manuelle V1');
    putenv('DELIVERY_WORKFLOW_MODE=courier');$config=require $root.'/Config/app.php';
    $assert($config['delivery_workflow_mode']==='courier','Réactivation sans migration');
    putenv('DELIVERY_WORKFLOW_MODE=unexpected');$config=require $root.'/Config/app.php';
    $assert($config['delivery_workflow_mode']==='manual','Valeur inconnue refusée en mode sûr');
} finally {
    if($previous===false)putenv('DELIVERY_WORKFLOW_MODE');else putenv('DELIVERY_WORKFLOW_MODE='.$previous);
}

echo "DELIVERY_WORKFLOW_MODE_OK (manuel par défaut, bascule réversible, valeur invalide fermée).\n";
