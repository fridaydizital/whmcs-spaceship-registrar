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

    // One WHMCS cache row contains only the four annual USD amounts per TLD.
    // A 30 hour TTL allows the daily job to run slightly later the next day.
    private const SCOPE = '@friday-pricing';
    private const RATES = 'usd-v1';
    private const TTL = 108000;

    public static function isRegistrarSave($description)
    {
        return preg_match("/^Domain Registrar Modified:\\s*['\"]Spaceship['\"](?:\\s|$)/i", $description) === 1;
    }

    public static function onSave($description)
    {
        if (!self::isRegistrarSave($description)) return;
        // WHMCS may report the masked secret as modified on every save. Only a
        // different API key can identify another account's price catalog.
        $accountChanged = preg_match("/['\"]APIKey['\"]/i", $description);
        if ($accountChanged) Cache::forget(self::SCOPE, self::RATES);
        $keys = array_keys(FridayPricing::FIELDS + FridayPricing::FLAGS);
        if (!preg_match("/['\"](?:" . implode('|', $keys) . ")['\"]/i", $description)) return;
        self::dispatch(true);
    }

    public static function dispatch($onSave)
    {
        $mode = $onSave ? 'settings' : 'daily';
        try {
            $engine = FridayPricing::current();
            if (!$onSave && !$engine->enabled('DailyBdt')) return;
            $sync = new self($engine);
            $stats = $sync->run(true, $onSave);
            $status = ['time'=>time(), 'ok'=>true, 'changed'=>$stats['changed'],
                'added'=>$stats['added'], 'source'=>$stats['sourceTime']];
            Cache::set(self::SCOPE, 'last-status', $status, 7*86400);
            $message = $stats['added'].' TLDs added, '.$stats['changed'].' prices updated, '
                .count($stats['noAnnualPrice']).' without annual prices.';
        } catch (\Throwable $ex) {
            Cache::set(self::SCOPE, 'last-status', ['time'=>time(), 'ok'=>false], 7*86400);
            $message = 'failed. Check the rate, markup, registration minimum, BDT currency and Spaceship API. '.get_class($ex);
        }
        // Do not log registrar settings, API responses, or customer information.
        logActivity('Spaceship BDT '.$mode.' sync: '.$message);
    }

    public static function statusHtml()
    {
        $s = Cache::get(self::SCOPE, 'last-status');
        if (!$s) return '';
        if (empty($s['ok'])) {
            return '<br><strong class="text-danger">Price sync failed. Check settings and the Activity Log.</strong>';
        }
        return '<br><strong>Last sync</strong> '.date('Y-m-d H:i:s', (int)$s['time'])
            .' &middot; '.(int)$s['changed'].' prices updated, '.(int)$s['added'].' TLDs added'
            .' &middot; USD costs from '.date('Y-m-d H:i:s', (int)$s['source']);
    }

    private function feed($onSave)
    {
        if ($onSave) {
            $cached = Cache::get(self::SCOPE, self::RATES);
            if (isset($cached['time'], $cached['rates']) && $cached['time']>time()-self::TTL
                && is_array($cached['rates']) && $cached['rates']) return $cached;
        }
        $rates = [];
        foreach ($this->engine->catalog() as $tld=>$item) {
            $rates[$tld] = [
                FridayPricing::usdAmount($item, 'register', true),
                FridayPricing::usdAmount($item, 'register', false),
                FridayPricing::usdAmount($item, 'renew', false),
                FridayPricing::usdAmount($item, 'transfer', false),
            ];
        }
        return ['time'=>time(), 'rates'=>$rates, 'fresh'=>true];
    }

    public function run($apply=false, $onSave=false)
    {
        $feed = $this->feed($onSave);
        $restricted = $this->restricted();
        // Finish all network requests before taking any database locks.
        return DB::connection()->transaction(function() use ($feed, $restricted, $apply) {
            $engine = $this->engine;
            if ($apply) {
                DB::table('tblregistrars')->where('registrar','spaceship')->lockForUpdate()->get(['setting']);
                // An admin may have changed a rate while the daily catalog was loading.
                $engine = FridayPricing::current();
            }
            $stats = $this->applyRates($engine, $feed['rates'], $restricted, $apply);
            if ($apply && !empty($feed['fresh'])) {
                Cache::set(self::SCOPE, self::RATES, ['time'=>$feed['time'],'rates'=>$feed['rates']], self::TTL);
            }
            $stats['sourceTime'] = $feed['time'];
            return $stats;
        });
    }

    private function applyRates($e, $all, $restricted, $apply)
    {
        $skip=$e->excluded();
        $prices=[];
        $unpriced=[];
        $columns=['register'=>$e->enabled('PromoBdt') ? 0 : 1, 'renew'=>2, 'transfer'=>3];
        foreach ($all as $t=>$costs) {
            $row=[];
            foreach ($columns as $op=>$index) {
                if (empty($costs[$index])) continue;
                $row[$op]=$e->sell($e->cost($costs[$index])*FridayPricing::term('.'.$t),$op);
            }
            if (isset($row['register'],$row['renew'])) $prices['.'.$t]=$row;
            else $unpriced[]=$t;
        }
        if (!$prices || count($prices)<count($all)*0.90) throw new RuntimeException('No valid TLD prices');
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
    }
}
