<?php
namespace Spaceship;

use WHMCS\Database\Capsule as DB;
use RuntimeException;

final class FridaySync
{
    private $engine;
    public function __construct(FridayPricing $engine)
    {
        $this->engine=$engine;
    }

    private function restricted()
    {
        $additionaldomainfields=[];
        foreach (['dist.additionalfields.php','additionalfields.php'] as $file) {
            $path=ROOTDIR.'/resources/domains/'.$file;
            if (is_file($path)) require $path;
        }
        // Names requiring eligibility declarations, local presence or manual review.
        $manual='abogado ad archi barcelona bot cat charity cpa dealer eco edu eu gmbh id insurance law lotto music my new nyc pharmacy realtor realty ski sport bank jobs post travel xxx';
        foreach (['.app','.dev','.bio'] as $suffix) {
            // WHMCS collects these HTTPS acknowledgements at checkout.
            if (array_column($additionaldomainfields[$suffix] ?? [],'Type')===['tickbox']) unset($additionaldomainfields[$suffix]);
        }
        return array_merge(array_keys($additionaldomainfields),array_map(function($v){return '.'.$v;},explode(' ',$manual)));
    }

    public function run($apply=false)
    {
        $e=$this->engine;
        $all=$e->catalog();
        $restricted=$this->restricted();
        $skip=$e->excluded();
        $prices=[];
        $unpriced=[];
        foreach ($all as $t=>$item) {
            $row=[];
            foreach (FridayPricing::OPS as $op=>$field) {
                try {
                    $row[$op]=$e->sell($e->quote($item,$op)*FridayPricing::term('.'.$t),$op);
                } catch (RuntimeException $ex) {
                    if (strpos($ex->getMessage(),'Check Spaceship setting')===0) throw $ex;
                }
            }
            if (isset($row['register'],$row['renew'])) $prices['.'.$t]=$row;
            else $unpriced[]=$t;
        }
        if (!$prices || count($prices)<count($all)*0.90) throw new RuntimeException('No valid TLD prices');
        return DB::connection()->transaction(function() use ($prices,$restricted,$skip,$apply,$all,$unpriced,$e) {
            $currencies=DB::table('tblcurrencies')->get();
            if (count($currencies)!==1 || $currencies[0]->code!=='BDT' || !$currencies[0]->default) {
                throw new RuntimeException('Daily sync requires a BDT-only store');
            }
            $currency=$currencies[0]->id;
            $existing=DB::table('tbldomainpricing')->lockForUpdate()->get()->keyBy('extension');
            if ($existing->count() > count($all)*2 && $existing->where('autoreg','spaceship')->count()>count($all)*2) throw new RuntimeException('Incomplete catalog');
            $order=(int)$existing->max('order');
            $records=DB::table('tblpricing')->whereIn('type',['domainregister','domainrenew','domaintransfer'])
                ->where('currency',$currency)->lockForUpdate()->get()->groupBy('relid');
            $stats=['total'=>count($all),'noAnnualPrice'=>$unpriced,'review'=>[],'added'=>0,'changed'=>0,'existing'=>[]];
            foreach ($prices as $ext=>$row) {
                $tld=$existing->get($ext);
                $column=FridayPricing::term($ext)===2 ? 'qsetupfee' : 'msetupfee';
                if (in_array($ext,$skip,true)) continue;
                if (!$tld) {
                    if (!$e->enabled('AddTlds') || in_array($ext,$restricted,true)) {
                        $stats['review'][]=$ext;
                        continue;
                    }
                    $stats['added']++;
                    if (!$apply) continue;
                    $id=DB::table('tbldomainpricing')->insertGetId([
                        'extension'=>$ext,'autoreg'=>'spaceship','order'=>++$order,'eppcode'=>1,
                        'dnsmanagement'=>0,'emailforwarding'=>0,'idprotection'=>0,'group'=>'',
                        'grace_period'=>-1,'redemption_grace_period'=>-1,'redemption_grace_period_fee'=>-1,
                        'grace_period_fee'=>0,'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')
                    ]);
                    foreach (FridayPricing::OPS as $op=>$field) {
                        DB::table('tblpricing')->insert([
                            'type'=>'domain'.$op,'currency'=>$currency,'relid'=>$id,'msetupfee'=>$column==='msetupfee' ? ($row[$op] ?? -1) : -1,
                            'qsetupfee'=>$column==='qsetupfee' ? ($row[$op] ?? -1) : -1,'ssetupfee'=>-1,'asetupfee'=>-1,'bsetupfee'=>-1,'tsetupfee'=>0,
                            'monthly'=>-1,'quarterly'=>-1,'semiannually'=>-1,'annually'=>-1,'biennially'=>-1,'triennially'=>0
                        ]);
                    }
                } elseif ($tld->autoreg==='spaceship') {
                    $stats['existing'][$ext]=$row;
                    foreach ($records->get($tld->id,[]) as $rec) {
                        $op=substr($rec->type,6);
                        if (!isset($row[$op]) || $rec->$column<=0 || (float)$rec->$column===$row[$op]) continue;
                        $stats['changed']++;
                        if ($apply) DB::table('tblpricing')->where('id',$rec->id)->update([$column=>$row[$op]]);
                    }
                }
            }
            return $stats;
        });
    }
}
