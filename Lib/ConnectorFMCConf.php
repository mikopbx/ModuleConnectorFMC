<?php
/**
 * Copyright © MIKO LLC - All Rights Reserved
 * Unauthorized copying of this file, via any medium is strictly prohibited
 * Proprietary and confidential
 * Written by Alexey Portnov, 12 2019
 */

namespace Modules\ModuleConnectorFMC\Lib;

use MikoPBX\Common\Models\ExternalPhones;
use MikoPBX\Common\Models\PbxSettings;
use MikoPBX\Common\Models\PbxSettingsConstants;
use MikoPBX\Common\Models\Sip;
use MikoPBX\Core\System\Directories;
use MikoPBX\Core\System\PBX;
use MikoPBX\Core\System\Processes;
use MikoPBX\Core\System\SystemMessages;
use MikoPBX\Core\System\Util;
use MikoPBX\Modules\Config\ConfigClass;
use Modules\ModuleConnectorFMC\Lib\RestAPI\Controllers\ApiController;
use Modules\ModuleConnectorFMC\Models\ModuleConnectorFMC;
use Modules\ModuleConnectorFMC\Models\TrunksFMC;


class ConnectorFMCConf extends ConfigClass
{
    private const SYSLOG_TAG = 'ModuleConnectorFMC';

    /**
     * Receive information about mikopbx main database changes
     *
     * @param $data
     */
    public function modelsEventChangeData($data): void
    {
        $scriptPath = $this->moduleDir.'/bin/init-asterisk.php';
        $phpPath    = Util::which('php');
        if ( $data['model'] === PbxSettings::class && $data['recordId'] === PbxSettingsConstants::SIP_PORT ) {
            shell_exec("$phpPath -f $scriptPath");
        }elseif ( $data['model'] === Sip::class || $data['model'] ===  ExternalPhones::class) {
            shell_exec("$phpPath -f $scriptPath");
        }elseif ( $data['model'] === ModuleConnectorFMC::class && in_array($data['recordId'],['rtpPortStart', 'sipPort', 'rtpPortEnd'], true)) {
            shell_exec("$phpPath -f $scriptPath restart");
            PBX::sipReload();
            PBX::dialplanReload();
        }elseif ($data['model'] === ModuleConnectorFMC::class || $data['model'] === TrunksFMC::class){
            shell_exec("$phpPath -f $scriptPath");
            PBX::sipReload();
            PBX::dialplanReload();
        }
    }

    /**
     * Prepares additional contexts sections in the extensions.conf file
     * @see https://docs.mikopbx.com/mikopbx-development/module-developement/module-class#extensiongencontexts
     *
     * @return string
     */
    public function extensionGenContexts(): string
    {
        $conf = '';
        $settings = ModuleConnectorFMC::findFirst(['columns' => 'sipPort']);
        if(!$settings){
            return '';
        }
        $trunks = TrunksFMC::find(['columns' => 'outputEndpoint AS id,providerType,extensions'])->toArray();
        foreach ($trunks as $trunk){
            if(intval($trunk['providerType']) === TrunksFMC::PROVIDER_TYPE_B24){
                $conf.= '['.$trunk['id'].'-incoming]'.PHP_EOL.
                        'exten => _.!,1,NoOp()'.PHP_EOL.
                        '    same => n,Set(callId=${PJSIP_HEADER(read,X-Extension-Number)})'.PHP_EOL.
                        '    same => n,Set(CALLERID(num)=${callId})'.PHP_EOL.
                        '    same => n,Set(CALLERID(name)=${callId})'.PHP_EOL.
                        '    same => n,Dial(PJSIP/'.$trunk['id'].'/sip:${EXTEN}@127.0.0.1:'.$settings->sipPort.',,f(${callId} <${callId}>))'.PHP_EOL.
                        'exten => _[hit],1,Hangup()';
            }elseif (intval($trunk['providerType']) === TrunksFMC::PROVIDER_TYPE_MCN) {
                $conf .= '['.$trunk['id'].'-incoming]'.PHP_EOL;
                $conf .= 'exten => _X!,1,NoOp(--- Incoming call ---)'.PHP_EOL;
                $conf .= '    same => n,Set(CHANNEL(language)=ru-ru)'.PHP_EOL;
                $conf .= '    same => n,Set(CHANNEL(hangup_handler_wipe)=hangup_handler,s,1)'.PHP_EOL;
                $conf .= '    same => n,Set(__FROM_DID=${EXTEN})'.PHP_EOL;
                $conf .= '    same => n,Set(__FROM_CHAN=${CHANNEL})'.PHP_EOL;
                $conf .= '    same => n,Set(__M_CALLID=${CHANNEL(callid)})'.PHP_EOL;
                $conf .= '    same => n,Set(__TRANSFER_OPTIONS=t)'.PHP_EOL;
                $conf .= '    same => n,Set(M_TIMEOUT=600)'.PHP_EOL;
                $conf .= '    same => n,ExecIf($["${CHANNEL(channeltype)}" != "Local"]?Gosub(set_from_peer,s,1))' . PHP_EOL;
                $conf .= '    same => n,Progress()'.PHP_EOL;
                $conf .= '    same => n,Playback(silence/1,noanswer)'.PHP_EOL;
                $conf .= '	  same => n,GosubIf($["${DIALPLAN_EXISTS('.$trunk['id'].'-find-did-incoming'.',${EXTEN},1)}" == "1"]?'.$trunk['id'].'-find-did-incoming'.',${EXTEN},1) '.PHP_EOL;
                $conf .= '    same => n,Dial(Local/did2user@internal-incoming,600,${TRANSFER_OPTIONS}Kg)'.PHP_EOL;
                $conf .= '    same => n,Hangup()'.PHP_EOL.PHP_EOL;

                // Только сотрудники, реально подключённые к FMC данного провайдера (см. ConfigureAsterisk::makeExtensions).
                $fmcExtensions = array_filter(explode(',', (string)$trunk['extensions']));
                $extensionData = array_filter(
                    ConfigureAsterisk::getPbxNumbers(),
                    static function ($number) use ($fmcExtensions) {
                        return in_array((string)$number, $fmcExtensions, true);
                    },
                    ARRAY_FILTER_USE_KEY
                );
                $conf .= '['.$trunk['id'].'-find-did-incoming]'.PHP_EOL;
                foreach ($extensionData as $number => $mobile){
                    $conf .= "exten => $number,1,NoOp(--- Incoming call ---)".PHP_EOL;
                    $conf .= '	same => n,GotoIf($["${DIALPLAN_EXISTS(none-incoming,'.$mobile.',1)}" == "1"]?none-incoming,'.$mobile.',1) '.PHP_EOL;
                    $conf .= '	same => n,return'.PHP_EOL;
                }

                $conf .= '[all-outgoing-'.$trunk['id'].'-custom]'.PHP_EOL;
                foreach ($extensionData as $number => $mobile){
                    $conf .= "exten => _.X!/$number,1,Dial(PJSIP/$trunk[id]/sip:".'${EXTEN}'."@127.0.0.1:$settings->sipPort,600,TKU(dial_answer)b(dial_create_chan,s,1))".PHP_EOL;
                }
                $conf .= 'exten => _.X!,2,Hangup()'.PHP_EOL;
            }
        }
        return $conf;
    }

    /**
     * Prepares additional peers data in the pjsip.conf file
     * @see https://docs.mikopbx.com/mikopbx-development/module-developement/module-class#generatepeerspj
     *
     * @return string
     */
    public function generatePeersPj(): string
    {
        $settings = ModuleConnectorFMC::findFirst(['columns' => 'sipPort']);
        if(!$settings){
            return '';
        }
        $trunks = TrunksFMC::find(['columns' => 'outputEndpoint AS id,outputEndpointSecret AS pass,providerType'])->toArray();
        $config = '';
        foreach ($trunks as $trunk) {
            if(intval($trunk['providerType']) === TrunksFMC::PROVIDER_TYPE_B24){
                $config.= "[".$trunk['id']."-AUTH]" . PHP_EOL .
                    "type = auth" . PHP_EOL .
                    "username = ".$trunk['id'] . PHP_EOL .
                    "password = ".$trunk['pass'] . PHP_EOL . PHP_EOL .

                    "[".$trunk['id']."]" . PHP_EOL .
                    "type = aor" . PHP_EOL .
                    "max_contacts = 5" . PHP_EOL .
                    "maximum_expiration = 3600" . PHP_EOL .
                    "minimum_expiration = 60" . PHP_EOL .
                    "default_expiration = 120" . PHP_EOL .
                    "qualify_frequency = 60" . PHP_EOL .
                    "qualify_timeout = 3.0" . PHP_EOL . PHP_EOL .

                    "[".$trunk['id']."]" . PHP_EOL .
                    "type = endpoint" . PHP_EOL .
                    "100rel = no" . PHP_EOL .
                    "context = ".$trunk['id']."-incoming" . PHP_EOL .
                    "dtmf_mode = auto" . PHP_EOL .
                    "disallow = all" . PHP_EOL .
                    "allow = opus" . PHP_EOL .
                    "allow = alaw" . PHP_EOL .
                    "allow = h264" . PHP_EOL .
                    "rtp_symmetric = yes" . PHP_EOL .
                    "force_rport = yes" . PHP_EOL .
                    "rewrite_contact = yes" . PHP_EOL .
                    "ice_support = no" . PHP_EOL .
                    "direct_media = no" . PHP_EOL .
                    "contact_user = ".$trunk['id']. PHP_EOL .
                    "sdp_session = mikopbx" . PHP_EOL .
                    "language = ru-ru" . PHP_EOL .
                    "aors = ".$trunk['id'] . PHP_EOL .
                    "timers = no" . PHP_EOL .
                    "rtp_timeout = 30" . PHP_EOL .
                    "rtp_timeout_hold = 30" . PHP_EOL .
                    "auth = ".$trunk['id']."-AUTH" . PHP_EOL .
                    "inband_progress = yes" . PHP_EOL .
                    "tone_zone = ru" . PHP_EOL;
            }elseif (intval($trunk['providerType']) === TrunksFMC::PROVIDER_TYPE_MCN) {
                $config .= "[".$trunk['id']."]" . PHP_EOL;
                $config .= 'type = identify' . PHP_EOL;
                $config .= 'endpoint = '.$trunk['id'] . PHP_EOL;
                // $config .= 'match = 127.0.0.1'. PHP_EOL;
                $config .= 'match = 127.0.0.1:'.$settings->sipPort . PHP_EOL;
                $config .= PHP_EOL;

                $config .= "[".$trunk['id']."]" . PHP_EOL;
                $config .= 'type = aor' . PHP_EOL;
                $config .= 'max_contacts = 1' . PHP_EOL;
                $config .= 'maximum_expiration = 3600' . PHP_EOL;
                $config .= 'minimum_expiration = 60' . PHP_EOL;
                $config .= 'default_expiration = 120' . PHP_EOL;
                $config .= 'contact = sip:127.0.0.1:'.$settings->sipPort . PHP_EOL;
                $config .= 'qualify_frequency = 60' . PHP_EOL;
                $config .= 'qualify_timeout = 3.0' . PHP_EOL;
                $config .= PHP_EOL;

                $config .= "[".$trunk['id']."]" . PHP_EOL;
                $config .= 'type = endpoint' . PHP_EOL;
                $config .= '100rel = no' . PHP_EOL;
                $config .= "context = ".$trunk['id']."-incoming" . PHP_EOL;
                $config .= 'dtmf_mode = auto' . PHP_EOL;
                $config .= 'disallow = all' . PHP_EOL;
                $config .= 'allow = alaw' . PHP_EOL;
                $config .= 'rtp_symmetric = yes' . PHP_EOL;
                $config .= 'force_rport = yes' . PHP_EOL;
                $config .= 'rewrite_contact = yes' . PHP_EOL;
                $config .= 'ice_support = no' . PHP_EOL;
                $config .= 'direct_media = no' . PHP_EOL;
                $config .= 'from_user = ; username' . PHP_EOL;
                $config .= 'from_domain = 127.0.0.1' . PHP_EOL;
                $config .= 'contact_user = ; username' . PHP_EOL;
                $config .= 'sdp_session = mikopbx' . PHP_EOL;
                $config .= 'language = ru-ru' . PHP_EOL;
                $config .= "aors = ".$trunk['id'] . PHP_EOL;
                $config .= 'timers = no' . PHP_EOL;
                $config .= 'rtp_timeout = 30' . PHP_EOL;
                $config .= 'rtp_timeout_hold = 30' . PHP_EOL;
                $config .= 'inband_progress = yes' . PHP_EOL;
                $config .= 'tone_zone = ru' . PHP_EOL;
            }
        }
        return $config;
    }

    public function onAfterModuleEnable(): void
    {
        parent::onAfterModuleEnable();
        $scriptPath = $this->moduleDir.'/bin/init-asterisk.php';
        $phpPath    = Util::which('php');
        shell_exec("$phpPath -f $scriptPath start");
        PBX::sipReload();
        PBX::dialplanReload();
    }

    public function onAfterModuleDisable(): void
    {
        parent::onAfterModuleDisable();
        $scriptPath = $this->moduleDir.'/bin/init-asterisk.php';
        $phpPath    = Util::which('php');
        shell_exec("$phpPath -f $scriptPath stop");
        PBX::sipReload();
        PBX::dialplanReload();
    }

    public static function getLogDir():string
    {
        return Directories::getDir(Directories::CORE_LOGS_DIR) . '/ModuleConnectorFMC';
    }

    /**
     * astlogdir of the dedicated Asterisk. Single source of truth: it is substituted
     * into Calls/templates/asterisk-pattern.conf and used to find the log to rotate.
     */
    public static function getAsteriskLogDir():string
    {
        return self::getLogDir() . '/logs';
    }

    public static function getCallDir():string
    {
        return dirname(__DIR__).'/db/CALL_DATA';
    }

    /**
     * Path to a call state file, or null when the id cannot name one.
     * The id comes from a SIP response header (VI-Call-ID) or from an unauthenticated REST
     * payload, so it has to be a single name inside CALL_DATA and never a path.
     */
    public static function getCallDataFile(string $id): ?string
    {
        if ($id === '' || $id === '.' || $id === '..'
            || strpos($id, "\0") !== false || $id !== basename($id)) {
            return null;
        }
        return self::getCallDir() . '/' . $id;
    }

    public static function getB24UsersDir():string
    {
        return dirname(__DIR__).'/db/B24_USERS';
    }

    public static function getAmiPort():string
    {
        return ModuleConnectorFMC::getValueByKey('amiPort');
    }

    /**
     * Path to the asterisk.conf of the dedicated (second) Asterisk instance.
     * Must be passed via -C, otherwise the CLI addresses the main PBX Asterisk.
     */
    public static function getAsteriskConfPath():string
    {
        return dirname(__DIR__).'/Calls/asterisk/asterisk.conf';
    }

    /**
     * Rotates the specified PBX log file.
     * @param string $fileName The name of the log file to rotate.
     */
    public static function rotatePbxLog(string $fileName = 'full'): void
    {
        $di = MikoPBXVersion::getDefaultDi();
        if ($di === null) {
            return;
        }
        $astConfPath = self::getAsteriskConfPath();
        // Without a readable -C file Asterisk does not exit: it prints a warning to stderr and
        // falls back to the built-in paths, whose astrundir is the MAIN PBX Asterisk one. The
        // reload would then reopen the main instance's logs while the dedicated one keeps
        // writing to the rotated inode, and that file is never rotated again. Skip instead.
        if (!is_readable($astConfPath)) {
            SystemMessages::sysLogMsg(
                self::SYSLOG_TAG,
                "Skipped log rotation: $astConfPath is not readable",
                LOG_WARNING
            );
            return;
        }

        $asteriskPath = Util::which('asterisk');
        $loggerPath   = Util::which('logger');
        $logFile      = self::getAsteriskLogDir() . '/' . $fileName;
        $reloadCmd    = "$asteriskPath -C '$astConfPath' -rx 'logger reload'";

        // Self-heal. A rotation whose reload failed leaves the writer on the renamed file and no
        // $fileName at all (nocreate). logrotate then skips the section on every later run
        // (missingok), so postrotate never fires again and the renamed file grows without limit.
        // Reopen the channels here, before rotating, so that state cannot become permanent.
        if (!file_exists($logFile)) {
            $out = [];
            $rc  = 0;
            Processes::mwExec("$reloadCmd 2>&1", $out, $rc);
            if ($rc !== 0) {
                SystemMessages::sysLogMsg(
                    self::SYSLOG_TAG,
                    "Could not reopen $logFile before rotation: " . implode('; ', $out),
                    LOG_WARNING
                );
            }
        }

        // Without the reload the dedicated Asterisk keeps writing to the rotated file (nocreate).
        $reloadFailed = $loggerPath . ' -t ' . self::SYSLOG_TAG . ' '
            . escapeshellarg("asterisk logger reload failed after rotating $logFile");
        // rotate 9, as the core keeps for its own logs: rotation runs hourly, so a small depth
        // would leave only a few hours of history on a busy trunk.
        $text_config = "\"$logFile\" {
    nocreate
    nocopytruncate
    compress
    delaycompress
    start 0
    rotate 9
    size 10M
    missingok
    noolddir
    postrotate
        $reloadCmd > /dev/null 2> /dev/null || $reloadFailed
    endscript
}";
        $varEtcDir = $di->getShared('config')->path('core.varEtcDir');
        $path_conf = $varEtcDir . '/ModuleConnectorFMC_' . $fileName . '.conf';
        file_put_contents($path_conf, $text_config);

        // Rotation by size needs no -f: logrotate rotates a file over its `size` on every run.
        // A state file of its own: logrotate >= 3.16 locks it, and a shared one makes concurrent
        // runs exit with code 3 and skip the rotation. Errors go to syslog, never to /dev/null.
        $statePath     = $varEtcDir . '/ModuleConnectorFMC_' . $fileName . '.status';
        $logrotatePath = Util::which('logrotate');
        $sh            = Util::which('sh');
        $command       = 'out=$(' . $logrotatePath . ' -s ' . escapeshellarg($statePath) . ' '
            . escapeshellarg($path_conf) . ' 2>&1); rc=$?; '
            . 'if [ "$rc" -ne 0 ] || [ -n "$out" ]; then '
            . $loggerPath . ' -t ' . self::SYSLOG_TAG . ' '
            . escapeshellarg("logrotate $path_conf exited with code ") . '"$rc: $out"; fi';
        Processes::mwExecBg("$sh -c " . escapeshellarg($command));
    }

    /**
     * @param array $tasks
     */
    public function createCronTasks(array &$tasks): void
    {
        $phpPath    = Util::which('php');
        // Почасовая, как у ядра: size 10M проверяется только в момент запуска logrotate,
        // суточный запуск оставлял росту лога неограниченное окно между 01:00 и 01:00.
        $tasks[]    = "0 * * * * $phpPath $this->moduleDir/bin/rotate-logs.php > /dev/null 2>&1".PHP_EOL;
        $tasks[]    = "*/1 * * * * $phpPath $this->moduleDir/bin/init-asterisk.php > /dev/null 2>&1".PHP_EOL;
    }

    /**
     * REST API модуля.
     * @return array[]
     */
    public function getPBXCoreRESTAdditionalRoutes(): array
    {
        return [
            [ApiController::class, 'onCallAnswer','/pbxcore/api/module-connector-fmc/on-call-answer', 'post', '/', true],
        ];
    }
}