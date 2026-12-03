<?php
/**
 * Copyright (C) MIKO LLC - All Rights Reserved
 * Unauthorized copying of this file, via any medium is strictly prohibited
 * Proprietary and confidential
 * Written by Nikolay Beketov, 4 2020
 *
 */

namespace Modules\ModuleConnectorFMC\Lib\RestAPI\Controllers;

use MikoPBX\Core\System\SystemMessages;
use MikoPBX\PBXCoreREST\Controllers\Modules\ModulesControllerBase;
use Modules\ModuleConnectorFMC\Lib\ConnectorFMCConf;
use Modules\ModuleConnectorFMC\Lib\Manager;

class ApiController extends ModulesControllerBase
{
    /**
     * curl -X POST -d '{"crmId":80001}' http://127.0.0.1/pbxcore/api/module-connector-fmc/on-call-answer
     * // Задача с параметрами:
     *
     */
    public function onCallAnswer():void
    {
        $postData   = $this->request->getPost();
        SystemMessages::sysLogMsg("B24_REST", json_encode($_SERVER['REMOTE_ADDR']));
        if(($postData['event'] ?? '') === 'ONVOXIMPLANTCALLSTART'){
            $cid = (string)($postData['data']['CALL_ID'] ?? '');
            // The route is registered with NoAuth, so CALL_ID is attacker-controlled. It must name
            // a file directly in CALL_DATA: resolve it and require the parent to be that directory,
            // otherwise ../ in the id turns the unlink below into arbitrary file deletion.
            $callDir      = realpath(ConnectorFMCConf::getCallDir());
            $callDataFile = $cid === '' ? false : realpath(ConnectorFMCConf::getCallDir()."/$cid");
            if($callDir !== false && $callDataFile !== false && is_file($callDataFile)
                && dirname($callDataFile) === $callDir){
                $call = json_decode(file_get_contents($callDataFile), true);
                if(!empty($call['SRC_CHAN']) && !empty($call['DST_CHAN'])){
                    $am = new Manager();
                    $am->connect('127.0.0.1:'.ConnectorFMCConf::getAmiPort());
                    $commandParams = [
                        'Channel'      => $call['SRC_CHAN'],
                        'ExtraChannel' => $call['DST_CHAN'],
                        'Exten'        => 's',
                        'Context'      => "orig-src-bridge",
                        'Priority'     => '1',
                        'ExtraExten'   => 'h',
                        'ExtraContext' => "orig-src-bridge",
                        'ExtraPriority'=> '1',
                    ];
                    $am->sendRequest('Redirect',$commandParams);
                }
                unlink($callDataFile);
            }
        }
        $this->response->sendRaw();
    }
}