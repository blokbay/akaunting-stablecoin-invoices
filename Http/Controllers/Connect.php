<?php

namespace Modules\Blokbay\Http\Controllers;

use App\Abstracts\Http\Controller;
use App\Utilities\Modules as Utility;
use Illuminate\Http\Request;
use Modules\Blokbay\Services\Blokbay;
use Modules\Blokbay\Services\BlokbayConnect;

/**
 * "Connect with Blokbay" (one click) and "start with just a wallet". Administrators of the company only (permission
 * update-blokbay-settings, checked here). Start: a keyed hash of the Laravel CSRF token in the link. Return from Blokbay: a GET without token,
 * accepted only with the random one-time state kept in the session of this administrator (removed before the check, 30 minutes).
 * Wallet only: POST with the CSRF token of Laravel (VerifyCsrfToken). The PKCE verifier never leaves this server.
 */
class Connect extends Controller
{
    protected function allowed(): void
    {
        abort_unless(user() && user()->can('update-blokbay-settings'), 403);
    }

    /** Token of the start link: a keyed hash of the CSRF token of the session, so the CSRF token itself never appears in a URL. */
    public static function startToken(): string
    {
        return hash_hmac('sha256', 'blokbay-connect-start|' . csrf_token(), (string) config('app.key'));
    }

    public function start(Request $request)
    {
        $this->allowed();

        abort_unless(hash_equals(self::startToken(), (string) $request->query('t', '')), 403);

        $state = BlokbayConnect::newState() + ['user' => (int) user()->id, 'company' => (int) company_id()];

        $request->session()->put('blokbay.connect', $state);

        return redirect()->away(Blokbay::connect()->connectUrl([
            'site' => Blokbay::siteUrl(),
            'return' => route('blokbay.connect.return', ['company_id' => company_id()]),
            'webhook' => Blokbay::webhookUrl(company_id()),
            'platform' => 'akaunting',
            'state' => $state['state'],
            'verifier' => $state['verifier'],
        ]));
    }

    public function finish(Request $request)
    {
        $this->allowed();

        $saved = $request->session()->pull('blokbay.connect');

        if (is_array($saved) && ((int) ($saved['user'] ?? 0) !== (int) user()->id || (int) ($saved['company'] ?? 0) !== (int) company_id())) {
            $saved = null;
        }

        $check = BlokbayConnect::checkReturn($saved, (string) $request->query('state', ''), (string) $request->query('code', ''), (string) $request->query('error', ''));

        if ($check !== 'ok') {
            return $this->back($check);
        }

        $connect = Blokbay::connect();
        $res = $connect->token((string) $request->query('code', ''), (string) $saved['verifier']);

        if (empty($res['secret_key'])) {
            return $this->back('failed');
        }

        $this->save($res, 'connect');

        return $this->back('connected');
    }

    public function express(Request $request)
    {
        $this->allowed();

        $res = Blokbay::connect()->express([
            'site' => Blokbay::siteUrl(),
            'email' => trim((string) $request->input('blokbay_email', '')),
            'wallet' => trim((string) $request->input('blokbay_wallet', '')),
            'platform' => 'akaunting',
            'webhook' => Blokbay::webhookUrl(company_id()),
        ]);

        if (empty($res['secret_key'])) {
            return $this->back($res['error'] ?? 'failed');
        }

        $this->save($res, 'express');

        return $this->back('activated');
    }

    protected function back(string $result)
    {
        return redirect()->route('blokbay.settings.edit', ['blokbay_connect' => $result]);
    }

    /** The keys are kept like the manual ones (encrypted by Laravel); the new account replaces the previous one. */
    protected function save(array $keys, string $via): void
    {
        setting()->set('blokbay.secret_key', Blokbay::encrypt($keys['secret_key']));
        setting()->set('blokbay.webhook_secret', Blokbay::encrypt($keys['webhook_secret']));
        setting()->set('blokbay.connected', json_encode(['email' => $keys['email'], 'via' => $via, 'time' => time()]));
        setting()->set('blokbay.webhook_seen', '');
        setting()->set('blokbay.coins', '');
        setting()->save();

        Utility::clearPaymentMethodsCache();
    }
}
