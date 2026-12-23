<?php
namespace Spaceship;

use RuntimeException;
use WHMCS\Database\Capsule;

/** Persist payment-bearing requests before sending them. Never repeat an uncertain POST. */
final class Operations
{
    private $params;
    private $client;
    private $domain;

    public function __construct(array $params, $client)
    {
        $this->params = $params;
        $this->client = $client;
        $this->domain = strtolower($params['domainname']);
    }

    public static function expiry($info)
    {
        $raw = $info['expirationDate'] ?? null;
        if (!is_string($raw) || !preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d))?$/D', $raw, $match)
            || !checkdate((int)$match[2], (int)$match[3], (int)$match[1])) {
            throw new RuntimeException('Spaceship returned a missing or invalid expiration date.');
        }
        return substr($raw, 0, 10);
    }

    // WHMCS uses MySQL/MariaDB. A session lock covers the read, submit and
    // confirmation window without holding a database transaction across HTTP.
    public function locked(callable $callback)
    {
        $db = Capsule::connection()->getPdo();
        $key = 'spaceship:'.sha1($this->domain);
        $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$key]);
        $held = (int)$lock->fetchColumn();
        $lock->closeCursor();
        if ($held !== 1) {
            throw new RuntimeException('Another Spaceship request is in progress. Check its result before retrying.');
        }
        try {
            return $callback($this);
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }

    private function load($kind)
    {
        $state = Cache::pending($this->domain, 'pending_'.$kind);
        if ($state === null) return null;
        if (is_string($state) && $kind === 'registration') {
            // v2.2.5 saved the ID alone, or the literal "unknown".
            return ['id'=>$state];
        }
        if (!is_array($state) || !array_key_exists('id', $state)
            || (!empty($state['domainId']) && !empty($this->params['domainid'])
                && (int)$state['domainId'] !== (int)$this->params['domainid'])) {
            throw new RuntimeException('Unresolved Spaceship request. Review it before proceeding.');
        }
        return $state;
    }

    private function save($kind, array $state)
    {
        $key = 'pending_'.$kind;
        Cache::set($this->domain, $key, $state, 30 * 86400);
        if (Cache::pending($this->domain, $key) !== $state) {
            throw new RuntimeException('Cannot persist Spaceship progress. Review the registrar before retrying.');
        }
    }

    public function resume($kind)
    {
        $state = $this->load($kind);
        return $state === null ? null : $this->confirm($kind, $state, 2);
    }

    public function submit($kind, array $body)
    {
        $actions = ['registration'=>'RegisterDomain', 'renewal'=>'RenewDomain', 'transfer'=>'TransferDomain'];
        $paths = ['registration'=>'', 'renewal'=>'/renew', 'transfer'=>'/transfer'];
        $state = ['id'=>null, 'since'=>time(), 'domainId'=>(int)($this->params['domainid'] ?? 0)];
        if ($kind === 'renewal') {
            $state['before'] = self::expiry(['expirationDate'=>$body['currentExpirationDate']]);
            $state['years'] = $body['years'];
        }
        $this->save($kind, $state);
        try {
            $this->client->request('POST', '/domains/'.$this->domain.$paths[$kind], $body, $actions[$kind]);
        } catch (\Throwable $e) {
            // Only a definite rejection allows a fresh request. A timeout can hide a charge.
            if (preg_match('/^Spaceship API Error \((400|401|403|404|405|409|422|429)\)/', $e->getMessage())) {
                Cache::forget($this->domain, 'pending_'.$kind);
                if ($kind === 'registration') Cache::forget($this->domain, 'pending_nameservers');
                throw $e;
            }
            if ($kind === 'registration') {
                $hosts = \_spaceship_nameserver_hosts($this->params);
                if ($hosts) Cache::set($this->domain, 'pending_nameservers', $hosts, 30 * 86400);
            }
            throw new RuntimeException('Spaceship response uncertain. Check the account before retrying.');
        }
        $id = $this->client->getLastHeader('spaceship-async-operationid');
        if (self::validId($id)) {
            $state['id'] = $id;
            $this->save($kind, $state);
        }
        if ($kind === 'registration') {
            $hosts = \_spaceship_nameserver_hosts($this->params);
            if ($hosts) Cache::set($this->domain, 'pending_nameservers', $hosts, 30 * 86400);
        }
        return $this->confirm($kind, $state, 20);
    }

    private static function validId($id)
    {
        return is_string($id) && strtolower($id) !== 'unknown' && preg_match('/^[a-zA-Z0-9_-]+$/D', $id);
    }

    private function owned()
    {
        $info = \_spaceship_get_domain_info($this->params, true);
        if (strtolower($info['name'] ?? '') !== $this->domain || ($info['lifecycleStatus'] ?? '') !== 'registered') {
            throw new RuntimeException('Spaceship has not confirmed this domain in the account.');
        }
        self::expiry($info);
        return $info;
    }

    private function confirm($kind, array $state, $wait)
    {
        if ($kind === 'transfer' && !empty($state['started'])) {
            $status = $this->transferSync();
            if (!empty($status['failed'])) return ['error'=>$status['reason']];
            return ['success'=>true]; // initiation confirmed, TransferSync checks completion
        }
        $hasId = self::validId($state['id']);
        $operation = !empty($state['accepted']) ? ['status'=>'success'] : ($hasId ? \_spaceship_wait_for_operation($this->client, $state['id'], $wait) : ['status'=>'pending']);
        $key = 'pending_'.$kind;
        if ($operation['status'] === 'failed') {
            Cache::forget($this->domain, $key);
            if ($kind === 'registration') Cache::forget($this->domain, 'pending_nameservers');
            return ['error'=>'Spaceship '.$kind.' failed. '.($operation['message'] ?? '')];
        }
        $confirmed = $operation['status'] === 'success';
        if ($kind === 'renewal') {
            if ($confirmed && empty($state['accepted'])) {
                $state['accepted'] = true;
                $this->save($kind, $state);
            }
            // Guard against stale status, including a two-year .ai renewal advancing by one year.
            $info = $this->owned();
            $before = new \DateTimeImmutable($state['before']);
            $target = $before->modify('+'.(int)$state['years'].' years');
            if ($before->format('m-d') === '02-29' && $target->format('m-d') === '03-01') {
                $target = $target->modify('-1 day');
            }
            $confirmed = ($confirmed || !$hasId) && self::expiry($info) >= $target->format('Y-m-d');
        } elseif ($kind === 'registration' && !$confirmed && (!$hasId || $wait <= 2)) {
            $info = $this->owned();
            $registered = strtotime($info['registrationDate'] ?? '');
            // Never assign a pre-existing domain to another order.
            $confirmed = !empty($state['since']) && $registered && $registered >= $state['since'] - 300 && $registered <= time() + 300;
        } elseif ($kind === 'transfer' && !$confirmed && !$hasId) {
            $transfer = $this->transferDetails();
            $start = strtotime($transfer['startedAt'] ?? '');
            $confirmed = in_array($transfer['status'], ['pending','completed'], true)
                && $start >= $state['since'] - 300 && $start <= time() + 300;
        }
        if (!$confirmed) {
            return ['error'=>'Spaceship '.$kind.' pending. Verify the account before retrying.'];
        }
        if ($kind === 'transfer') {
            $state['started'] = true;
            $this->save($kind, $state);
        } else {
            Cache::forget($this->domain, $key);
            Cache::clear($this->domain);
            if ($kind === 'registration') \_spaceship_apply_pending_nameservers($this->params);
        }
        return ['success'=>true];
    }

    private function transferDetails()
    {
        $details = $this->client->request('GET', '/domains/'.$this->domain.'/transfer', [], 'GetTransferStatus');
        if (!isset($details['status']) || ($details['direction'] ?? 'in') !== 'in') {
            throw new RuntimeException('Unable to confirm an inbound transfer.');
        }
        return $details;
    }

    public function transferSync()
    {
        $state = $this->load('transfer');
        if ($state && empty($state['started']) && self::validId($state['id'])) {
            $op = \_spaceship_wait_for_operation($this->client, $state['id'], 0);
            if ($op['status'] === 'failed') {
                Cache::forget($this->domain, 'pending_transfer');
                return ['failed'=>true, 'reason'=>'Spaceship rejected the transfer request.'];
            }
            if ($op['status'] !== 'success') return ['completed'=>false, 'failed'=>false];
        }
        try {
            $result = $this->transferDetails();
            if (isset($state['since'], $result['startedAt']) && strtotime($result['startedAt']) < $state['since'] - 300) {
                throw new RuntimeException('Spaceship returned a previous transfer. Review the current request.');
            }
            $status = $result['status'];
        } catch (\Exception $e) {
            // The transfer endpoint describes ongoing transfers and may return 404 after completion.
            if (strpos($e->getMessage(), 'Spaceship API Error (404)') !== 0) throw $e;
            $status = 'checkOwnership';
        }
        if ($status === 'pending') return ['completed'=>false, 'failed'=>false];
        if (in_array($status, ['cancelled','canceled','failed','rejected'], true)) {
            Cache::forget($this->domain, 'pending_transfer');
            return ['failed'=>true, 'reason'=>'Spaceship transfer '.$status.'.'];
        }
        if (!in_array($status, ['completed','checkOwnership'], true)) {
            throw new RuntimeException('Unrecognized Spaceship transfer status.');
        }
        $expiry = self::expiry($this->owned());
        Cache::forget($this->domain, 'pending_transfer');
        return ['completed'=>true, 'expirydate'=>$expiry, 'failed'=>false];
    }
}
