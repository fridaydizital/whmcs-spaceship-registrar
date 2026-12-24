<?php
namespace Spaceship;

use WHMCS\Database\Capsule as DB;
use RuntimeException;

final class FridayPricing
{
    const OPS = ['register'=>'RegisterPct', 'renew'=>'RenewPct', 'transfer'=>'TransferPct'];
    const FIELDS = [
        'UsdBdt'=>'BDT per USD', 'RegisterPct'=>'Registration markup (%)',
        'MinRegisterBdt'=>'Minimum registration price (BDT)',
        'RenewPct'=>'Renewal markup (%)', 'TransferPct'=>'Transfer markup (%)',
        'PremiumPct'=>'Premium markup (%)', 'SkipTlds'=>'Excluded TLDs (comma separated)'
    ];
    const FLAGS = ['DailyBdt'=>'Daily BDT pricing sync', 'AddTlds'=>'Add eligible TLDs',
        'PromoBdt'=>'Use promotional registration costs', 'PremiumBdt'=>'Enable premium domains'];
    private $s;
    private $client;

    public function __construct(array $settings, $client)
    {
        $this->s=$settings;
        $this->client=$client;
    }

    public static function current()
    {
        $module=new \WHMCS\Module\Registrar();
        $module->load('spaceship');
        $s=$module->getSettings();
        return new self($s, _spaceship_get_client($s));
    }

    public static function term($ext)
    {
        return $ext==='.ai' ? 2 : 1;
    }

    public function excluded()
    {
        return array_map(function($v){return '.'.ltrim(strtolower(trim($v)),'.');},explode(',', $this->s['SkipTlds'] ?? ''));
    }

    public function enabled($name)
    {
        return ($this->s[$name] ?? '') === 'on';
    }

    private function number($key, $min, $max)
    {
        $v=$this->s[$key] ?? '';
        if (!is_numeric($v) || !is_finite((float)$v) || $v<$min || $v>$max) {
            throw new RuntimeException('Check Spaceship setting '.$key);
        }
        return (float)$v;
    }

    public function cost($usd)
    {
        if (!is_numeric($usd) || !is_finite((float)$usd) || $usd<=0) {
            throw new RuntimeException('Missing or invalid USD cost');
        }
        return round($usd*$this->number('UsdBdt',1,10000),2);
    }

    public function sell($cost,$op,$premium=false)
    {
        $key=($premium || $op==='premium') ? 'PremiumPct' : self::OPS[$op];
        $price=round($cost*(1+$this->number($key,0,1000)/100),2);
        if ($cost<=0 || $price<=0 || $price>9999999.99) {
            throw new RuntimeException('Price outside supported range');
        }
        if ($op==='register') {
            $minimum=trim((string)($this->s['MinRegisterBdt'] ?? ''));
            if ($minimum!=='') {
                if (!preg_match('/^[0-9]{1,7}(?:\.[0-9]{1,2})?$/D',$minimum)) {
                    throw new RuntimeException('Check Spaceship setting MinRegisterBdt');
                }
                $price=max($price,(float)$minimum);
            }
        }
        return $price;
    }

    public static function usdAmount(array $item,$op,$final)
    {
        foreach ($item['prices'][$op] ?? [] as $p) {
            if (($p['period']['unit'] ?? '')!=='y' || ($p['period']['value'] ?? 0)!=1) continue;
            $v=$p['priceInDefaultCurrency'][$final ? 'finalPrice' : 'regularPrice'] ?? [];
            if (strtoupper($v['currency'] ?? '')!=='USD') break;
            $amount=$v['amount'] ?? null;
            if (is_numeric($amount) && is_finite((float)$amount) && $amount>0) return (float)$amount;
        }
        return null;
    }

    public function quote(array $item,$op,$premium=false)
    {
        $final=$premium || ($op==='register' && $this->enabled('PromoBdt'));
        return $this->cost(self::usdAmount($item,$op,$final));
    }

    public function catalog()
    {
        $all=[];
        $total=null;
        for ($offset=0; $offset<5000; $offset+=25) {
            $data=$this->client->request('GET','/tlds/pricing',['take'=>25,'skip'=>$offset]);
            if (!$total) $total=(int)($data['total'] ?? 0);
            if ($total<1 || $total!==($data['total'] ?? null) || empty($data['items'])) break;
            foreach ($data['items'] as $item) {
                $t=$item['tld'] ?? '';
                if (!preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+){0,2}$/D',$t) || isset($all[$t])) {
                    throw new RuntimeException('Unexpected TLD list');
                }
                $all[$t]=$item;
            }
            if (count($all)===$total) return $all;
        }
        throw new RuntimeException('Incomplete Spaceship catalog');
    }

    public function imports()
    {
        $result=new \WHMCS\Results\ResultsList();
        foreach ($this->catalog() as $t=>$item) {
            try {
                $years=self::term('.'.$t);
                $row=(new \WHMCS\Domain\TopLevel\ImportItem())->setExtension('.'.$t)
                    ->setMinYears($years)->setMaxYears($years)->setCurrency('BDT')
                    ->setRegisterPrice($years*$this->quote($item,'register'))
                    ->setRenewPrice($years*$this->quote($item,'renew'));
                try {
                    $row->setTransferPrice($years*$this->quote($item,'transfer'))->setEppRequired(true);
                } catch (RuntimeException $ex) {
                    // WHMCS uses null for unavailable transfers, never a zero selling price.
                }
                $result->append($row);
            } catch (RuntimeException $e) { continue; }
        }
        return $result;
    }

    public function premiumCosts(array $item)
    {
        if (!$this->enabled('PremiumBdt') || self::term(strstr($item['domain'] ?? '', '.'))!==1) return false;
        $out=['CurrencyCode'=>'BDT'];
        foreach ($item['premiumPricing'] ?? [] as $p) {
            $op=$p['operation'] ?? '';
            // WHMCS picks the transfer hook if both register and transfer are supplied.
            if (!in_array($op,['register','renew'],true)) continue;
            if (strtoupper($p['currency'] ?? '')!=='USD') return false;
            $out[$op]=$this->cost($p['price'] ?? 0);
            $this->sell($out[$op],$op,true);
        }
        return isset($out['register'],$out['renew']) ? $out : false;
    }

    /** Legacy calls without pricing fields can still use manual prices. */
    public function requiresVerification()
    {
        return $this->enabled('DailyBdt') || $this->enabled('PremiumBdt')
            || $this->enabled('AddTlds') || $this->enabled('PromoBdt')
            || array_key_exists('UsdBdt', $this->s) || !empty($this->s['premiumCost'])
            || array_filter(array_intersect_key($this->s, array_flip(['RegisterPct','RenewPct','TransferPct','PremiumPct'])),
                static function ($value) { return $value !== null && $value !== ''; }) !== [];
    }

    public function verify(array $params,$op)
    {
        $this->number('UsdBdt', 1, 10000);
        $name=strtolower($params['domainname']);
        $ext=strstr($name,'.');
        $years=self::term($ext);
        if ($years===2 && $op!=='transfer' && (int)($params['regperiod'] ?? 0)!==2) {
            throw new RuntimeException('This extension requires a two-year order.');
        }
        $reply=$this->client->request('POST','/domains/pricing/query',['domains'=>[$name]]);
        $item=$reply['domains'][0] ?? [];
        $class=$item['priceClass'] ?? '';
        if (($item['domain'] ?? '')!==$name || !in_array($class,['standard','premium'],true)) {
            throw new RuntimeException('Cannot confirm domain cost. Review manually.');
        }
        $premium=$class==='premium';
        $cost=$this->quote($item,$op,$premium);
        $expected=(float)($params['premiumCost'] ?? 0);
        if ($premium) {
            if ($years!==1 || !$this->enabled('PremiumBdt') || empty($params['premiumEnabled']) ||
                ($params['regperiod'] ?? 1)!=1 || abs($expected-$cost)>0.001) {
                throw new RuntimeException('Premium cost changed or not confirmed. Review order.');
            }
            return;
        }
        if ($expected>0) throw new RuntimeException('Domain classification changed.');
        if ($op==='renew' || !$this->enabled('DailyBdt') || in_array(strstr($name,'.'),$this->excluded(),true)) return;
        $cost*=$years;
        $retail=DB::table('tblpricing as p')->join('tbldomainpricing as d','d.id','=','p.relid')
            ->join('tblcurrencies as c','p.currency','=','c.id')->where('c.code','BDT')
            ->where('d.extension',$ext)->where('d.autoreg','spaceship')
            ->where('p.type','domain'.$op)->value($years===2 ? 'p.qsetupfee' : 'p.msetupfee');
        if (!$retail || $retail<$this->sell($cost,$op)) {
            throw new RuntimeException('Live cost exceeds published pricing. Refresh and review order.');
        }
        if (!empty($params['domainid'])) {
            $paid=DB::table('tbldomains')->where('id',$params['domainid'])->value('firstpaymentamount');
            if ($paid!==null && (float)$paid<$this->sell($cost,$op)) {
                throw new RuntimeException('Order price below required retail. Review before purchase.');
            }
        }
    }
}
