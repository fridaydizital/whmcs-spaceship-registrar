<?php
// Additional regression cases run by ModuleTest.php with a mock transport only.

    $domain='/domains/example.com';
    $client=fresh();
    $client->on('GET',$domain.'/transfer',['status'=>'pending']);
    check('Transfer status helper reads pending',(spaceship_GetTransferStatus($base)['status']??null)==='pending');
    foreach ([true,false] as $en) {
        $client=fresh();
        $client->on('PUT',$domain.'/transfer/lock',null,204);
        $v=spaceship_SaveRegistrarLock($base+['lockenabled'=>$en?'locked':'unlocked']);
        check('Set lock '.(int)$en,!empty($v['success']) && ($client->sent('PUT',$domain.'/transfer/lock')[0]['params']['isLocked']??null)===$en);
        $client->on('PUT',$domain.'/privacy/preference',null,204);
        $v=spaceship_IDProtectToggle($base+['protectenable'=>$en]);
        check('Privacy '.(int)$en,!empty($v['success']) && ($client->sent('PUT',$domain.'/privacy/preference')[0]['params']['privacyLevel']??null)===($en?'high':'public'));
    }
    $ns=$domain.'/personal-nameservers/ns1';
    $params=$base+['nameserver'=>'ns1.example.com','ipaddress'=>'192.0.2.1','newipaddress'=>'192.0.2.2'];
    $client=fresh();
    $client->on('PUT',$ns,[],204);
    $client->on('DELETE',$ns,[],204);
    $v=spaceship_RegisterNameserver($params);
    check('Child nameserver create',!empty($v['success']) && ($client->sent('PUT',$ns)[0]['params']['ips']??null)===['192.0.2.1']);
    $v=spaceship_ModifyNameserver($params);
    check('Child nameserver update',!empty($v['success']) && ($client->sent('PUT',$ns)[1]['params']['ips']??null)===['192.0.2.2']);
    $v=spaceship_DeleteNameserver($params);
    check('Child nameserver delete',!empty($v['success']) && count($client->sent('DELETE',$ns))===1);
    foreach(['registered','grace1','grace2','redemption'] as $st) {
        $client=fresh();
        $client->on('GET',$domain,['lifecycleStatus'=>$st,'expirationDate'=>'2027-01-05T08:00:00.000Z']);
        $v=spaceship_Sync($base);
        check("valid sync $st",($v['expirydate']??null)==='2027-01-05' && $v['active']===($st==='registered') && $v['expired']===($st!=='registered') && $v['redemption']===($st==='redemption'));
    }
    $client=fresh();
    $client->on('GET',$domain,['expirationDate'=>'2027-01-05T08:00:00.000Z']);
    $client->on('POST',$domain.'/renew',['detail'=>'Invalid request'],422);
    check('Immediate renewal error handled',!empty(spaceship_RenewDomain($base+['regperiod'=>1])['error']));
    $client=fresh();
    $client->on('GET',$domain,['expirationDate'=>'2027-01-05T08:00:00.000Z']);
    $client->on('POST',$domain.'/renew',null,202,['spaceship-async-operationid'=>'renew1']);
    $client->on('GET','/async-operations/renew1',['status'=>'failed','details'=>'Test failure']);
    $v=spaceship_RenewDomain($base+['regperiod'=>1]);
    check('Renewal accepted then failed must not succeed',empty($v['success']),json_encode($v).' polls='.count($client->sent('GET','/async-operations/renew1')));
    $client=fresh();
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('POST',$domain.'/transfer',null,202,['spaceship-async-operationid'=>'transfer1']);
    $client->on('GET','/async-operations/transfer1',['status'=>'failed','details'=>'Test failure']);
    $v=spaceship_TransferDomain($base+contactParams()+['regperiod'=>1,'eppcode'=>'test']);
    check('Transfer start accepted then failed must not succeed',empty($v['success']) && count($client->sent('POST',$domain.'/transfer'))===1,json_encode($v).' polls='.count($client->sent('GET','/async-operations/transfer1')));
    check('WHMCS TransferSync present',function_exists('spaceship_TransferSync'));
    $client=fresh();
    $client->on('GET',$domain,['detail'=>'Temporary failure'],503);
    $v=spaceship_GetRegistrarLock($base);
    check('Lock API outage does not report unlocked',$v!=='unlocked',json_encode($v).' calls='.count($client->sent('GET',$domain)));
    $client=fresh();
    $client->on('GET',$domain,['lifecycleStatus'=>'registered']);
    $v=spaceship_Sync($base);
    check('Missing expiration must not invent date',!isset($v['expirydate']),json_encode($v).' today='.date('Y-m-d'));
    $dns='/dns/records/example.com';
    $zone=['items'=>[['type'=>'A','name'=>'@','address'=>'192.0.2.1','ttl'=>300,'group'=>['type'=>'custom']],['type'=>'TXT','name'=>'test','value'=>'mock','ttl'=>300,'group'=>['type'=>'custom']]],'total'=>2];
    foreach (['missing'=>[],'malformed'=>['dnsrecords'=>'bad']] as $label=>$inputs) {
        $client=fresh();
        $client->on('GET',$dns,$zone);
        $client->on('DELETE',$dns,[],204);
        $v=spaceship_SaveDNS($base+$inputs);
        check("DNS $label input leaves records alone",count($client->sent('DELETE',$dns))===0,json_encode($v).' records deleted in mock='.count($client->sent('DELETE',$dns)[0]['params']??[]));
    }
    $rules=['UsdBdt'=>'140','RegisterPct'=>'20','RenewPct'=>'25','TransferPct'=>'15','PremiumPct'=>'10','PremiumBdt'=>'on','DailyBdt'=>'on','PromoBdt'=>'on','SkipTlds'=>''];
    $client=fresh();
    $v=spaceship_RegisterDomain(['domainname'=>'example.ai','regperiod'=>1]+$rules+$base+contactParams());
    check('1 year .ai blocked before purchase',isset($v['error']) && strpos($v['error'],'two-year')!==false && !$client->requests);
    foreach (['','0'] as $rate) {
        $client=fresh();
        $client->on('PUT','/contacts',['contactId'=>$contactId]);
        $client->on('POST',$domain,null,202,['spaceship-async-operationid'=>'regA']);
        $client->on('GET','/async-operations/regA',['status'=>'success']);
        $v=spaceship_RegisterDomain(['UsdBdt'=>$rate,'regperiod'=>1]+$rules+$base+contactParams());
        check('Invalid rate '.json_encode($rate).' blocks auto purchase',empty($v['success']) && !$client->sent('POST',$domain),'registration POST='.count($client->sent('POST',$domain)).', pricing query='.count($client->sent('POST','/domains/pricing/query')));
    }
    $client=fresh();
    $client->on('POST','/domains/pricing/query',['domains'=>[]]);
    $v=spaceship_RegisterDomain(['regperiod'=>1]+$rules+$base+contactParams());
    check('Missing quote with active settings blocks purchase',isset($v['error']) && !$client->sent('POST',$domain));
    $client=fresh();
    $client->on('POST','/domains/pricing/query',['detail'=>'Unavailable'],503);
    $v=spaceship_RegisterDomain(['regperiod'=>1]+$rules+$base+contactParams());
    check('Pricing outage blocks standard registration',isset($v['error']) && !$client->sent('POST',$domain));
    $client=fresh();
    $client->on('POST','/domains/pricing/query',['detail'=>'Unavailable'],503);
    $v=spaceship_RenewDomain(['regperiod'=>1]+$rules+$base);
    check('Pricing outage blocks renewal',isset($v['error']) && !$client->sent('POST',$domain.'/renew'));
    $client=fresh();
    $a=['period'=>['unit'=>'y','value'=>1],'priceInDefaultCurrency'=>['finalPrice'=>['amount'=>'100','currency'=>'USD'],'regularPrice'=>['amount'=>'100','currency'=>'USD']]];
    $d=['domain'=>'example.com','priceClass'=>'premium','prices'=>['register'=>[$a],'renew'=>[$a],'transfer'=>[$a]]];
    $client->on('POST','/domains/pricing/query',['domains'=>[$d]]);
    $v=spaceship_RegisterDomain(['regperiod'=>1]+$rules+$base+contactParams());
    check('Premium classification at fulfilment blocks standard purchase',isset($v['error']) && !$client->sent('POST',$domain));
    $params=['regperiod'=>1,'premiumEnabled'=>true,'premiumCost'=>14000]+$rules+$base+contactParams();
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('POST',$domain,null,202);
    $v=spaceship_RegisterDomain($params);
    check('Missing operation header prevents immediate success',isset($v['error']) && count($client->sent('POST',$domain))===1);
    $v=spaceship_RegisterDomain($params);
    check('Missing header does not duplicate on retry',isset($v['error']) && count($client->sent('POST',$domain))===1);
    check('Missing operation ID never polled as a literal word',!$client->sent('GET','/async-operations/unknown'),'GET unknown '.count($client->sent('GET','/async-operations/unknown')));
    $client=fresh();
    $client->on('POST','/domains/pricing/query',['domains'=>[$d]]);
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('POST',$domain,null,202,['spaceship-async-operationid'=>'regB']);
    $client->on('GET','/async-operations/regB',['status'=>'pending']);
    $v=spaceship_RegisterDomain($params);
    check('Pending registration marks order for review',isset($v['error']) && \Spaceship\Cache::get('example.com','pending_registration')['id']==='regB');
    $v=spaceship_RegisterDomain($params);
    check('Pending operation not purchased twice',isset($v['error']) && count($client->sent('POST',$domain))===1);
    $client=fresh();
    $client->on('POST','/domains/pricing/query',['domains'=>[$d]]);
    $client->on('GET',$domain,['expirationDate'=>'2027-01-05T08:00:00Z']);
    $client->on('POST',$domain.'/renew',null,202,['spaceship-async-operationid'=>'renew2']);
    $client->on('GET','/async-operations/renew2',['status'=>'failed']);
    $v=spaceship_RenewDomain($params);
    check('Premium renewal with active settings checks final status',empty($v['success']) && count($client->sent('POST',$domain.'/renew'))===1,json_encode($v));
    $client=fresh();
    $client->on('POST','/domains/pricing/query',['domains'=>[$d]]);
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('POST',$domain.'/transfer',null,202,['spaceship-async-operationid'=>'transfer2']);
    $client->on('GET','/async-operations/transfer2',['status'=>'failed']);
    $v=spaceship_TransferDomain($params+['eppcode'=>'test']);
    check('Premium transfer with active settings checks start status',empty($v['success']) && count($client->sent('POST',$domain.'/transfer'))===1,json_encode($v));

    $info=['name'=>'example.com','expirationDate'=>'2028-01-01T00:00:00Z','lifecycleStatus'=>'registered'];
    foreach (['', '2027-02-29', 'tomorrow', '2029-13-01', '2028-01-05T32:04:00Z', null, []] as $bad) {
        $client=fresh();
        $client->on('GET',$domain,['expirationDate'=>$bad]+$info);
        $v=spaceship_Sync($base);
        check('Sync rejects invalid expiry '.json_encode($bad),isset($v['error']) && !isset($v['expirydate']));
        $v=spaceship_RenewDomain($base+['regperiod'=>1]);
        check('Invalid expiry blocks renewal '.json_encode($bad),isset($v['error']) && !$client->sent('POST',$domain.'/renew'));
    }

    foreach (['pending','completed','cancelled','failed','unrecognized'] as $status) {
        $client=fresh();
        $client->on('GET',$domain.'/transfer',['direction'=>'in','status'=>$status]);
        $client->on('GET',$domain,$info);
        $v=spaceship_TransferSync($base);
        if ($status==='pending') $ok=isset($v['completed']) && !$v['completed'] && !$v['failed'];
        elseif ($status==='completed') $ok=!empty($v['completed']) && $v['expirydate']==='2028-01-01';
        elseif ($status==='unrecognized') $ok=isset($v['error']) && empty($v['completed']);
        else $ok=!empty($v['failed']) && !empty($v['reason']);
        check('TransferSync '.$status,$ok,json_encode($v));
    }
    foreach (['outbound','wrong domain','invalid date','not registered','outage','404 unconfirmed','404 owned'] as $case) {
        $client=fresh();
        $client->on('GET',$domain.'/transfer',['direction'=>$case==='outbound'?'out':'in','status'=>'completed'],
            $case==='outage'?503:(strpos($case,'404')===0?404:200));
        $detail=$info;
        if ($case==='wrong domain') $detail['name']='other.com';
        if ($case==='invalid date') $detail['expirationDate']=null;
        if ($case==='not registered') $detail['lifecycleStatus']='creating';
        $client->on('GET',$domain,$detail,$case==='404 unconfirmed'?404:200);
        $v=spaceship_TransferSync($base);
        check('TransferSync '.$case,$case==='404 owned'?!empty($v['completed']):isset($v['error']) && empty($v['completed']));
    }

    $client=fresh();
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('POST',$domain.'/transfer',null,202,['spaceship-async-operationid'=>'start1']);
    $client->on('GET','/async-operations/start1',['status'=>'pending']);
    $v=spaceship_TransferDomain($base+contactParams());
    check('Unconfirmed transfer is held',isset($v['error']) && count($client->sent('POST',$domain.'/transfer'))===1);
    $client->on('GET','/async-operations/start1',['status'=>'success']);
    $v=spaceship_TransferDomain($base+contactParams());
    check('Transfer retry resumes rather than resubmits',!empty($v['success']) && count($client->sent('POST',$domain.'/transfer'))===1);
    $client->on('GET',$domain.'/transfer',['direction'=>'in','status'=>'pending']);
    $v=spaceship_TransferSync($base);
    check('Transfer start is distinct from completion',isset($v['completed']) && !$v['completed']);
    $client->on('GET',$domain.'/transfer',['direction'=>'in','status'=>'cancelled']);
    spaceship_TransferSync($base);
    $v=spaceship_TransferSync($base);
    check('Cancelled transfer releases marker',!empty($v['failed']) && !\Spaceship\Cache::pending('example.com','pending_transfer'));

    $client=fresh();
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('POST',$domain.'/transfer',null,202);
    $client->on('GET',$domain.'/transfer',['direction'=>'in','status'=>'pending','startedAt'=>gmdate('c')]);
    $v=spaceship_TransferDomain($base+contactParams());
    check('No-ID transfer verified against incoming request',!empty($v['success']) && count($client->sent('GET',$domain.'/transfer'))===1);

    foreach (['missing','stale','pending','timeout'] as $case) {
        $client=fresh();
        $rparams=$base+['regperiod'=>1];
        $client->on('GET',$domain,$info);
        $client->on('POST',$domain.'/renew',null,$case==='timeout'?503:202,$case==='missing'?[]:['spaceship-async-operationid'=>'rtest']);
        $client->on('GET','/async-operations/rtest',['status'=>$case==='pending'?'pending':'success']);
        $v=spaceship_RenewDomain($rparams);
        check('Unconfirmed renewal held '.$case,isset($v['error']) && count($client->sent('POST',$domain.'/renew'))===1);
        $client->on('GET',$domain,['expirationDate'=>'2029-01-01T00:00:00Z']+$info);
        $client->on('GET','/async-operations/rtest',['status'=>'success']);
        $v=spaceship_RenewDomain($rparams);
        if (empty($v['success'])) $v=spaceship_RenewDomain($rparams);
        check('Renewal retry confirms once '.$case,!empty($v['success']) && count($client->sent('POST',$domain.'/renew'))===1);
    }
    $client=fresh();
    $client->on('GET','/domains/example.ai',['name'=>'example.ai']+$info);
    $client->on('GET','/domains/example.ai',['name'=>'example.ai','expirationDate'=>'2029-01-01T00:00:00Z']+$info);
    $client->on('POST','/domains/example.ai/renew',null,202,['spaceship-async-operationid'=>'ai-op']);
    $client->on('GET','/async-operations/ai-op',['status'=>'success']);
    $v=spaceship_RenewDomain(['domainname'=>'example.ai','regperiod'=>2]+$base);
    check('Partial two-year .ai renewal held',isset($v['error']) && count($client->sent('POST','/domains/example.ai/renew'))===1);

    foreach (['recent','preexisting','wrong domain'] as $case) {
        $client=fresh();
        $client->on('PUT','/contacts',['contactId'=>$contactId]);
        $client->on('POST',$domain,null,202);
        $client->on('GET',$domain,['registrationDate'=>gmdate('c',time()-($case==='preexisting'?86400:0)),
            'name'=>$case==='wrong domain'?'another.com':'example.com']+$info);
        $v=spaceship_RegisterDomain($base+contactParams()+['regperiod'=>1]);
        check('No-ID registration '.$case,(!empty($v['success'])===($case==='recent')) && count($client->sent('POST',$domain))===1 && !$client->sent('GET','/async-operations/unknown'));
    }

    $client=fresh();
    \Spaceship\Cache::set('example.com','pending_registration','unknown',3600);
    $client->on('GET',$domain,$info);
    $v=spaceship_RegisterDomain($base+contactParams()+['regperiod'=>1]);
    check('v2.2.5 unknown marker needs ownership review',isset($v['error']) && !$client->sent('GET','/async-operations/unknown') && !$client->sent('POST',$domain));
    $client=fresh();
    \Spaceship\Cache::set('example.com','pending_registration','oldID',-1);
    $v=spaceship_RegisterDomain($base+contactParams()+['regperiod'=>1]);
    check('Expired marker does not automatically allow purchase',isset($v['error']) && !$client->requests);
    $client=fresh();
    \WHMCS\Database\Capsule::$canLock=false;
    $v=spaceship_RenewDomain($base+['regperiod'=>1]);
    \WHMCS\Database\Capsule::$canLock=true;
    check('Concurrent billing attempt blocked',isset($v['error']) && !$client->requests);

    foreach (['','0','-1','nan','10001',null] as $rate) {
        foreach (['RegisterDomain','RenewDomain','TransferDomain'] as $fn) {
            $client=fresh();
            $v=call_user_func('spaceship_'.$fn,['UsdBdt'=>$rate,'regperiod'=>1]+$rules+$base+contactParams());
            check("Invalid rate ".json_encode($rate)." rejected for ".$fn,isset($v['error']) && !$client->requests);
        }
    }

    foreach ([[],[null],['broken'],[['type'=>'A','hostname'=>'','address'=>'']],
        [['type'=>'A','hostname'=>'home','address'=>'invalid']],
        [['type'=>'MX','hostname'=>'','address'=>'example.com','priority'=>'bad']],
        [['type'=>'TXT','address'=>['oops'],'hostname'=>'@']],
        [['type'=>'A','address'=>'192.0.2.1','hostname'=>'@'],['type'=>'A']],
        [['type'=>'CAA','hostname'=>'@','address'=>'test']]] as $i=>$records) {
        $client=fresh();
        $client->on('GET',$dns,$zone);
        $client->on('DELETE',$dns,[],204);
        $v=spaceship_SaveDNS($base+['dnsrecords'=>$records]);
        check('Invalid or destructive DNS submission rejected '.$i,isset($v['error']) && !$client->sent('DELETE',$dns) && !$client->sent('PUT',$dns));
    }

    foreach ([[['isLocked'=>true],'locked'],[['isLocked'=>false],'unlocked'],[['eppStatuses'=>['ok']],'unlocked'],
        [['eppStatuses'=>['clientTransferProhibited']],'locked'],[[],null],[['isLocked'=>'false'],null]] as $i=>$pair) {
        $client=fresh();
        $client->on('GET',$domain,$pair[0]);
        $v=spaceship_GetRegistrarLock($base);
        check('Lock status '.$i,$pair[1]===null?isset($v['error']):$v===$pair[1]);
    }
    $client=fresh();
    $v=spaceship_SaveRegistrarLock($base);
    check('Missing lock command never unlocks',isset($v['error']) && !$client->requests);

    // An explicitly cleared rate is not a legacy call, even when sync is disabled.
    foreach (['','0',null] as $rate) {
        $client=fresh();
        $v=spaceship_RegisterDomain(['UsdBdt'=>$rate,'regperiod'=>1]+$base+contactParams());
        check('Cleared rate stops purchase with flags off '.json_encode($rate),isset($v['error']) && !$client->requests);
    }
    $client=fresh();
    $client->on('GET',$dns,['items'=>[$zone['items'][0]],'total'=>2]);
    $v=spaceship_SaveDNS($base+['dnsrecords'=>[['hostname'=>'@','type'=>'A','address'=>'192.0.2.2']]]);
    check('Partial zone fetch aborts DNS change',isset($v['error']) && !$client->sent('DELETE',$dns) && !$client->sent('PUT',$dns));
    $client=fresh();
    $client->on('GET',$domain,['name'=>'other.com']+$info);
    $v=spaceship_Sync($base);
    check('Sync rejects response for a different domain',isset($v['error']) && !isset($v['expirydate']));
    $client=fresh();
    \Spaceship\Cache::set('example.com','pending_transfer',['id'=>'start','started'=>true],3600);
    $client->on('GET',$domain.'/transfer',['direction'=>'in','status'=>'cancelled']);
    $v=spaceship_TransferDomain($base+contactParams());
    check('Cancelled transfer retry cannot report success',isset($v['error']) && !$client->sent('POST',$domain.'/transfer'));
    $client=fresh();
    \Spaceship\Cache::set('example.com','pending_transfer',['id'=>'unfinished','started'=>false],3600);
    $client->on('GET','/async-operations/unfinished',['status'=>'failed']);
    $v=spaceship_TransferSync($base);
    check('TransferSync sees the failed initiation',!empty($v['failed']) && !$client->sent('GET',$domain.'/transfer'));
    $client=fresh();
    $client->on('POST',$domain,[],503);
    $client->on('PUT','/contacts',['contactId'=>$contactId]);
    $client->on('GET',$domain,['registrationDate'=>gmdate('c')]+$info);
    $client->on('PUT',$domain.'/nameservers',[],204);
    $cart=$base+contactParams()+['regperiod'=>1,'ns1'=>'ns1.host.test','ns2'=>'ns2.host.test'];
    $first=spaceship_RegisterDomain($cart);
    $v=spaceship_RegisterDomain($cart);
    check('Uncertain response reconciled without losing nameservers',isset($first['error']) && !empty($v['success']) &&
        count($client->sent('POST',$domain))===1 && count($client->sent('PUT',$domain.'/nameservers'))===1);
