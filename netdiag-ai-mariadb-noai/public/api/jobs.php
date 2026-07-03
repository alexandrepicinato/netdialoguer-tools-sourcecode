<?php
declare(strict_types=1);
require __DIR__.'/../../src/bootstrap.php';
use NetDiag\Database; use NetDiag\JobRepository; use NetDiag\SecurityPolicy;
try {
    $repo=new JobRepository(Database::pdo(app_config('database')));
    if($_SERVER['REQUEST_METHOD']==='GET'){
        $id=trim((string)($_GET['id']??''));
        if($id!==''){
            $job=$repo->find($id);
            if(!$job) json_response(['ok'=>false,'error'=>'Job não encontrado.'],404);
            json_response(['ok'=>true,'job'=>$job]);
        }
        json_response(['ok'=>true,'jobs'=>$repo->list((int)($_GET['limit']??30))]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST') json_response(['ok'=>false,'error'=>'Use GET ou POST.'],405);

    $in=json_input();
    $mode=(string)($in['mode']??'host_full');
    if(!in_array($mode,['host_full','general_full','port_scan','range_scan','unit_test'],true)) throw new InvalidArgumentException('Modo inválido.');

    $policy=new SecurityPolicy(app_config('security'));
    $profiles=app_config('profiles');
    $profile=(string)($in['profile']??'isp');
    $fallback=is_array($profiles[$profile]??null)?$profiles[$profile]:($profiles['isp']??[22,80,443]);
    $target=null; $cidr=null; $resolver=null; $ports=[]; $udp=[];
    $opts=is_array($in['options']??null)?$in['options']:[];
    if(isset($in['unit_type'])) $opts['unit_type']=(string)$in['unit_type'];

    if(in_array($mode,['host_full','port_scan'],true)){
        $target=$policy->normalizeHost((string)($in['target']??''));
        $policy->assertTargetAllowed($target);
        $ports=$policy->parsePorts($in['ports']??null,$fallback);
        $udp=$policy->parseUdpPorts($in['udp_ports']??null,$mode==='host_full'?[53,123,161]:[]);
    }

    if($mode==='unit_test'){
        $unit=(string)($opts['unit_type']??'ping');
        $targetless=['system_snapshot','local_network','general_dns','general_latency'];
        if(!in_array($unit,$targetless,true)){
            $target=$policy->normalizeHost((string)($in['target']??''));
            $policy->assertTargetAllowed($target);
        }
        $ports=$policy->parsePorts($in['ports']??null,[]);
        $udp=$policy->parseUdpPorts($in['udp_ports']??null,[]);
    }

    if($mode==='range_scan'){
        $cidr=trim((string)($in['cidr']??''));
        $policy->expandIpv4Cidr($cidr);
        $ports=$policy->parsePorts($in['ports']??null,app_config('security.range_top_ports',[22,80,443]));
    }

    if(in_array($mode,['host_full','general_full','unit_test'],true)){
        $resolver=$policy->normalizeResolver((string)($in['resolver']??''));
        $policy->assertResolverAllowed($resolver);
    }

    $useAi=array_key_exists('use_ai',$in)?(bool)$in['use_ai']:(array_key_exists('use_ai',$opts)?(bool)$opts['use_ai']:true);
    $opts['use_ai']=$useAi;

    $job=$repo->create(['mode'=>$mode,'target'=>$target,'cidr'=>$cidr,'resolver'=>$resolver,'use_ai'=>$useAi,'ports'=>$ports,'udp_ports'=>$udp,'options'=>$opts,'prompt'=>trim((string)($in['prompt']??'')),'created_by_ip'=>$_SERVER['REMOTE_ADDR']??null]);
    json_response(['ok'=>true,'job'=>$job],201);
} catch(Throwable $e){ api_exception_response($e); }
