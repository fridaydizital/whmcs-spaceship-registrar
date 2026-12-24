<?php
if (!defined('WHMCS')) exit;
$pricingPath=ROOTDIR.'/modules/registrars/spaceship/lib/Spaceship/';
if (!is_file($pricingPath.'FridayPricing.php') || !is_file($pricingPath.'FridaySync.php')) return;
require_once $pricingPath.'Cache.php';
require_once $pricingPath.'FridayPricing.php';
require_once $pricingPath.'FridaySync.php';

add_hook('DailyCronJob',1,function() {
    \Spaceship\FridaySync::dispatch(false);
});

// WHMCS 8.13 logs Registrar::saveSettings after persisting all the fields.
add_hook('LogActivity',1,function($vars) {
    $description=$vars['description'] ?? '';
    if (is_string($description)) \Spaceship\FridaySync::onSave($description);
});

$fridayPremium=function($vars) {
    try {
        $ext='.'.ltrim(strtolower($vars['tld'] ?? ''),'.');
        if (!\WHMCS\Database\Capsule::table('tbldomainpricing')->where('extension',$ext)
            ->where('autoreg','spaceship')->exists()) return [];
        $engine=\Spaceship\FridayPricing::current();
        if (!$engine->enabled('PremiumBdt')) return ['noSale'=>true];
        $out=['skipMarkup'=>true];
        foreach (['register','renew','transfer'] as $op) {
            if (isset($vars[$op]) && is_numeric($vars[$op]) && $vars[$op]>0) {
                $out[$op]=$engine->sell((float)$vars[$op],$op,true);
            }
        }
        return count($out)>1 ? $out : ['noSale'=>true];
    } catch (\Throwable $e) {
        return ['noSale'=>true];
    }
};
add_hook('PremiumPriceOverride',1,$fridayPremium);
add_hook('PremiumPriceRecalculationOverride',1,$fridayPremium);

// Scope contact validation to new Spaceship orders. Do not change global client requirements.
add_hook('ShoppingCartValidateCheckout',1,function($vars) {
    $domains=$_SESSION['cart']['domains'] ?? [];
    if (!$domains) return [];
    try {
        $names=[];
        foreach ($domains as $entry) {
            if (!in_array($entry['type'] ?? '',['register','transfer'],true)) continue;
            $name=strtolower(trim($entry['domain'] ?? '',". \t\r\n"));
            if (!strpos($name,'.')) continue;
            $names[$name]=strstr($name,'.');
        }
        if (!$names) return [];
        $extensions=\WHMCS\Database\Capsule::table('tbldomainpricing')->where('autoreg','spaceship')
            ->whereIn('extension',array_values($names))->pluck('extension')->all();
        if (!$extensions) return [];
        $module=new \WHMCS\Module\Registrar();
        $module->load('spaceship');
        $clientId=(int)($vars['clientId'] ?? 0);
        $contact=$_POST['contact'] ?? '';
        $fields=['firstname','lastname','email','address1','address2','city','state','postcode','country','phonenumber','companyname'];
        $data=[];
        if ($contact==='addingnew' || !$clientId) {
            foreach ($fields as $key) {
                $v=$contact==='addingnew' ? ($_POST['domaincontact'.$key] ?? '') : ($vars[$key] ?? $_POST[$key] ?? '');
                $data[$key]=is_string($v) ? $v : '';
            }
        } elseif ((int)$contact>0) {
            $data=(array)\WHMCS\Database\Capsule::table('tblcontacts')->where('userid',$clientId)
                ->where('id',(int)$contact)->select($fields)->first();
        } else {
            $data=(array)\WHMCS\Database\Capsule::table('tblclients')->where('id',$clientId)->select($fields)->first();
        }
        $clean=_spaceship_prepare_contact_data($data,'registrant');
        $invalid=_spaceship_invalid_fields($clean);
        if ($invalid) {
            return ['Domain registration requires valid contact details. Update your profile or select a domain contact. Check '.implode(', ',$invalid).'.'];
        }
        return [];
    } catch (\Throwable $e) {
        logActivity('Spaceship checkout validation failed: '.get_class($e));
        return ['Unable to validate domain contact. Please contact support before paying.'];
    }
});

// Registrar settings are loaded dynamically. Validate the submitted form only.
add_hook('AdminAreaFooterOutput', 1, function () {
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'configregistrars.php') return '';
    return <<<'HTML'
<script>
(function () {
    function reject(input, message, event) {
        event.preventDefault();
        event.stopImmediatePropagation();
        input.focus();
        input.setCustomValidity(message);
        input.reportValidity();
        input.setCustomValidity('');
    }
    function validate(form, event) {
        if (!form) return;
        const inputs = Array.from(form.querySelectorAll('input[name]'));
        const rate = inputs.find(el => /(^|\[)UsdBdt\]?$/.test(el.name));
        if (!rate || rate.disabled) return;
        const value = rate.value.trim();
        if (!/^(?:\d+\.?\d*|\.\d+)$/.test(value) || Number(value) < 1 || Number(value) > 10000) {
            return reject(rate, 'Enter a valid Spaceship BDT per USD rate from 1 to 10000.', event);
        }
        const minimum = inputs.find(el => /(^|\[)MinRegisterBdt\]?$/.test(el.name));
        if (!minimum || minimum.disabled) return;
        const amount = minimum.value.trim();
        if (amount && !/^\d{1,7}(?:\.\d{1,2})?$/.test(amount)) {
            reject(minimum, 'Enter 0 to 9999999.99 BDT with up to two decimal places, or leave blank.', event);
        }
    }
    document.addEventListener('submit', event => validate(event.target, event), true);
    document.addEventListener('click', event => {
        const button = event.target.closest('input[type=submit],button[type=submit]');
        if (button) validate(button.form, event);
    }, true);
})();
</script>
HTML;
});
