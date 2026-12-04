<?php
// php tests/QA/isolation-props.php --shops=13,14 --out=FILE.json   (LOCAL QA database: DB_DATABASE=zaylotix_qa; production only for a read-only run)
// php tests/QA/isolation-props.php --compare=A.json --with=B.json
//
// For each given shop, as that shop's owner, open the main screens through the real HTTP kernel (GET only — nothing is written) and record, per page:
// the HTTP status, the number of SQL queries it ran, and a sha256 of the Inertia component name + props (the page's data, exactly what the screen receives).
// Take the file BEFORE a change and AFTER it: for a shop the change is not meant for, the two files must be identical (query counts included).
// Volatile values (the CSRF token, clock-relative text) are removed before hashing.
ini_set('memory_limit', '768M');
set_time_limit(0);
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$opt = function (string $n, string $d = '') use ($argv) {
    foreach ($argv as $a) {
        if (str_starts_with($a, "--{$n}=")) {
            return substr($a, strlen($n) + 3);
        }
    }

    return $d;
};

if ($opt('compare')) {
    $A = json_decode(file_get_contents($opt('compare')), true);
    $B = json_decode(file_get_contents($opt('with')), true);
    $bad = 0;
    foreach ($A as $k => $v) {
        $same = isset($B[$k]) && $B[$k] === $v;
        echo ($same ? 'identical ' : 'DIFFERENT '), $k, $same ? '' : '  before='.json_encode($v).'  after='.json_encode($B[$k] ?? null), "\n";
        $bad += $same ? 0 : 1;
    }
    foreach ($B as $k => $_) {
        if (! isset($A[$k])) {
            echo "only in second: {$k}\n";
            $bad++;
        }
    }
    echo $bad ? "\n{$bad} DIFFERENCE(S)\n" : "\nALL ".count($A)." IDENTICAL (status, query count, page data)\n";
    exit($bad ? 1 : 0);
}

\Illuminate\Support\Carbon::setTestNow('2026-12-04 10:00:00'); // a frozen clock: pages that read the time of day (the restaurant home) must give the same data twice
config(['session.driver' => 'array']);
DB::statement('SET SESSION TRANSACTION READ ONLY');
$kernel = app(Illuminate\Contracts\Http\Kernel::class);

$strip = function ($v) use (&$strip) {
    if (is_array($v)) {
        $o = [];
        foreach ($v as $k => $x) {
            if (in_array($k, ['csrf_token', 'created_at_human', 'updated_at', 'assetVersion'], true)) {
                continue;
            }
            $o[$k] = $strip($x);
        }

        return $o;
    }

    // clock-relative words ("3 hours ago") drift by themselves
    return is_string($v) ? preg_replace('/\d+\s+(second|minute|hour|day|week|month|year)s?\s+(ago|from now)/i', 'X ago', $v) : $v;
};

$pages = ['/app/home', '/app/pos', '/app/stock', '/app/more', '/app/daily-khata?range=month', '/app/reports', '/app/returns', '/app/barcode-labels', '/app/sales', '/app/accounts', '/app/purchases', '/app/receipt-label-settings'];
$out = [];
foreach (array_filter(array_map('intval', explode(',', $opt('shops', '13,14')))) as $shopId) {
    $owner = User::where('shop_id', $shopId)->where('role', 'owner')->first();
    if (! $owner) {
        continue;
    }
    // the first request of a fresh process (and of each shop) only primes Inertia's asset version and answers 409 — it is thrown away
    foreach (array_merge(['/app/more'], $pages) as $i => $uri) {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        Tenancy::set($shopId);
        Auth::guard('web')->setUser($owner);
        $req = Request::create($uri, 'GET');
        $req->setUserResolver(fn () => $owner);
        $req->headers->set('X-Inertia', 'true');
        $req->headers->set('X-Inertia-Version', (string) \Inertia\Inertia::getVersion());
        app()->instance('request', $req);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $res = $kernel->handle($req);
            $status = $res->getStatusCode();
            $json = json_decode($res->getContent(), true);
        } catch (\Throwable $e) {
            $status = 500;
            $json = ['error' => get_class($e)];
        }
        $q = count(DB::getQueryLog());
        DB::disableQueryLog();
        $data = $strip(['component' => $json['component'] ?? null, 'props' => $json['props'] ?? $json]);
        if ($i === 0) {
            continue;
        }
        if ($d = $opt('dump', '')) { @mkdir($d, 0777, true); file_put_contents($d.'/'.$shopId.'_'.preg_replace('/\W+/', '_', $uri).'.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); }
        $out["shop{$shopId} {$uri}"] = ['status' => $status, 'queries' => $q, 'sha' => hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE))];
    }
}
file_put_contents($opt('out', 'isolation-props.json'), json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($out as $k => $v) {
    printf("%-52s %d  %3d queries  %s\n", $k, $v['status'], $v['queries'], substr($v['sha'], 0, 12));
}
