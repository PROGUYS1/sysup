#!/usr/bin/php
<?php
// ===================== CONFIG =====================
$confFile = __DIR__.'/tgconf.conf';
if (!file_exists($confFile)) {
    die("Telegram config missing: $confFile\n");
}

$conf = parse_ini_file($confFile);
if (!$conf || empty($conf['TOKEN']) || empty($conf['CHAT_ID'])) {
    die("Telegram config invalid\n");
}

$telegramBotToken = $conf['TOKEN'];
$telegramChatID   = $conf['CHAT_ID'];

// ===================== KEYWORDS =====================
$keywords = [
    "sex","porn","xxx","adult","nude","escort","fuck","milf","xvideos","pornhub","pussy","gay",
    "dick","boobs","camgirl","18plus","torrent","mp3songdownload","mp4download","movie download",
    "streaming","cinema","netflix","primevideo","casino","gambling","betting","lottery",
    "poker","blackjack","roulette","sportsbet","slots","bingo","alcohol","wine","beer",
    "vodka","whiskey","rum","cigar","tobacco","hookah","vape","liquor","smoke shop",
    "banking","forex","loan","mortgage","gov",".gov","state","news",".porn",".xxx",".adult"
];
$pattern = '/'.implode('|', array_map('preg_quote',$keywords)).'/i';

// ===================== PANEL DETECTION =====================
$whmapi = trim(shell_exec('which whmapi1'));
if (!empty($whmapi) && file_exists($whmapi)) {
    $panel = 'cpanel';
} elseif (is_dir('/usr/local/psa') || file_exists('/etc/psa/.psa.shadow')) {
    $panel = 'plesk';
} else {
    die("Unknown panel. Checked whmapi1, /usr/local/psa, /etc/psa/.psa.shadow\n");
}

// ===================== LIST ACCOUNTS =====================
$accounts = [];
if ($panel=='cpanel') {
    $accounts = explode("\n",trim(shell_exec("ls /var/cpanel/users")));
} elseif ($panel=='plesk') {
    $accounts = explode("\n",trim(shell_exec("plesk bin subscription --list")));
}

// ===================== SCAN & SUSPEND =====================
$serverIP = trim(shell_exec("hostname -I | awk '{print $1}'"));

foreach($accounts as $account){
    if(!$account) continue;
    $isSuspended = false;
    if($panel=='cpanel'){
        $status = shell_exec("whmapi1 accountsummary user=$account | grep -i 'suspended: 1'");
        if(strpos($status,'1')!==false) $isSuspended=true;
    } elseif($panel=='plesk'){
        $status = shell_exec("plesk bin subscription --info $account | grep -i 'status: suspended'");
        if(stripos($status,'suspended')!==false) $isSuspended=true;
    }
    if($isSuspended) continue;

    $suspendReason = '';
    if(preg_match($pattern,$account)) $suspendReason="Prohibited username detected";

    if(!$suspendReason){
        if($panel=='cpanel'){
            $userdataFile="/var/cpanel/userdata/$account/main";
            if(file_exists($userdataFile)){
                $content=file_get_contents($userdataFile);
                if(preg_match($pattern,$content)) $suspendReason="Prohibited domain name detected";
            }
        } elseif($panel=='plesk'){
            $domainData = shell_exec("plesk bin subscription --info $account");
            if(preg_match($pattern,$domainData)) $suspendReason="Prohibited domain name detected";
        }
    }

    if(!$suspendReason){
        $path = ($panel=='cpanel')?"/home/$account/public_html":"/var/www/vhosts/$account/httpdocs";
        if(is_dir($path)){
            $files = explode("\n",trim(shell_exec("find $path -type f -size -2M")));
            foreach($files as $file){
                if(!is_file($file)) continue;
                $content=@file_get_contents($file);
                if(!$content) continue;
                if(preg_match($pattern,$content)){
                    $suspendReason="Prohibited content detected";
                    break;
                }
            }
        }
    }

    if($suspendReason){
        if($panel=='cpanel'){
            shell_exec("whmapi1 suspendacct user=$account reason='$suspendReason' >/dev/null 2>&1");
        } elseif($panel=='plesk'){
            shell_exec("plesk bin subscription --suspend $account >/dev/null 2>&1");
        }

        if($telegramBotToken && $telegramChatID){
            $msg="🚨 Auto-Suspend Alert!\nServer IP: $serverIP\nPanel: $panel\nUsername/Domain: $account\nReason: $suspendReason";
            $url="https://api.telegram.org/bot$telegramBotToken/sendMessage";
            $data=['chat_id'=>$telegramChatID,'text'=>$msg];
            $ch=curl_init();
            curl_setopt($ch,CURLOPT_URL,$url);
            curl_setopt($ch,CURLOPT_POST,true);
            curl_setopt($ch,CURLOPT_POSTFIELDS,$data);
            curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
            curl_setopt($ch,CURLOPT_SSL_VERIFYPEER,false);
            curl_exec($ch);
            curl_close($ch);
        }
    }
}
?>
