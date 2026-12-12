<?php
declare(strict_types=1);
require_once __DIR__.'/requests.php';
require_once __DIR__.'/admin-collections.php';
require_once __DIR__.'/journeys.php';

function cmsRead(string $filename):array {
    return json_decode(file_get_contents($filename),true,64,JSON_THROW_ON_ERROR);
}
function cmsShape(mixed $input,mixed $default):bool {
    if(is_array($default)){
        if(!is_array($input)||count($input)!==count($default))return false;
        foreach($default as $key=>$value){
            if(!array_key_exists($key,$input)||!cmsShape($input[$key],$value))return false;
        }
        return true;
    }
    return is_string($input)&&trim($input)!==''&&strlen($input)<=4500&&!preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$input);
}
function cmsVersion(array $data):string{
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}
function adminContent(string $action,array $body):never {
    $dir=dataDir('admin');
    $path=$dir.'/content.json';
    $defaults=cmsRead(portfolioSeed().'/defaults.json');
    $file=fopen($dir.'/content.lock','c');
    if(!$file||!flock($file,LOCK_EX))reject(503,'unavailable');
    $original=is_file($path)?cmsRead($path):$defaults;
    $data=journeyDefaults($original,$defaults);
    if($action==='save'){
        if(($body['version']??null)!==cmsVersion($data)) reject(409,'conflict');
        $new=$body['content']??null;
        if(!is_array($new)||count($new)!==count($defaults)||!is_array($new['collections']??null))reject(422,'invalid');
        unset($defaults['collections']);
        $core=$new;
        unset($core['collections']);
        // Existing content may predate portrait uploads. An empty image restores the default.
        if(!is_array($core['profile']??null))reject(422,'profile');
        if(array_key_exists('image',$core['profile']) && $core['profile']['image']!==''
           && !portfolioImageFile($core['profile']['image']))reject(422,'image_file');
        unset($core['profile']['image'],$defaults['profile']['image']);
        if(!cmsShape($core,$defaults))reject(422,'required');
        if(!journeyValid($core['roads']))reject(422,'journey');
        $p=$new['profile'];
        if(!filter_var($p['mail'],FILTER_VALIDATE_EMAIL)||strlen($p['name'])>110||!preg_match('/^[A-Za-z0-9_]{5,32}$/D',$p['telegram'])
           ||!preg_match('/^[A-Za-z0-9-]{1,39}$/D',$p['github'])||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$p['linkedin']))reject(422,'profile');
        if(!validateCollections($new['collections']))reject(422,'collections');
        if(strlen(json_encode($new,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))>1800000)reject(413,'oversize');
        if(is_file($path))saveJson($dir.'/previous-content.json',$original);
        saveJson($path,$new);
        $data=$new;
    }
    flock($file,LOCK_UN);fclose($file);
    reply(200,['ok'=>true,'content'=>$data,'version'=>cmsVersion($data)]);
}
