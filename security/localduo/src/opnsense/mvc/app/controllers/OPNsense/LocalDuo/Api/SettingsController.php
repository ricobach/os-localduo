<?php
namespace OPNsense\LocalDuo\Api;

use OPNsense\Auth\LocalDuo;
use OPNsense\Base\ApiControllerBase;

/** Test entered credentials, without reading or returning saved secrets. */
class SettingsController extends ApiControllerBase
{
    public function checkAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed', 'message' => 'POST required'];
        }

        $input = $this->request->getPost();
        $ikey = trim((string)($input['ikey'] ?? ''));
        $skey = (string)($input['skey'] ?? '');
        $host = strtolower(trim((string)($input['host'] ?? '')));

        try {
            LocalDuo::assertCredentials($ikey, $skey, $host);
            LocalDuo::request(compact('ikey', 'skey', 'host'), 'GET', '/auth/v2/check');
            syslog(LOG_NOTICE, 'LocalDuo: context=connection_test outcome=success');
            return ['status' => 'ok', 'message' => 'Duo API connection successful'];
        } catch (\Throwable $e) {
            $reason = LocalDuo::diagnosticReason($e);
            syslog(LOG_NOTICE, 'LocalDuo: context=connection_test outcome=failed reason=' . $reason);
            // Predefined messages, never exception text or Duo response details.
            $messages = [
                'duo_configuration_invalid' => 'Enter a valid Duo IKEY, SKEY and API hostname.',
                'duo_api_timeout' => 'Duo API request timed out.',
                'duo_dns_failure' => 'Unable to resolve the Duo API hostname.',
                'duo_connection_failed' => 'Unable to connect to the Duo API.',
                'duo_tls_failed' => 'Duo API TLS validation failed.',
                'duo_api_unauthorized' => 'Duo rejected the API credentials or access.',
                'duo_api_rate_limited' => 'Duo API rate limit reached. Try again later.',
                'duo_api_server_error' => 'Duo API is returning a server error.',
                'duo_api_http_error' => 'Duo API returned an unexpected HTTP status.',
                'duo_api_rejected' => 'Duo API rejected the connection check.',
                'duo_invalid_response' => 'Duo API returned an invalid response.',
                'duo_network_error' => 'Duo API network request failed.'
            ];
            return [
                'status' => 'failed',
                'message' => $messages[$reason] ?? 'Duo connection test failed. Check the system log.'
            ];
        }
    }
    private function themeAction(string $command): array
    {
        $this->throwNotFullAdmin();
        if (!$this->request->isPost()) {
            return ['status' => 'failed', 'message' => 'POST required'];
        }
        try {
            $backend = new \OPNsense\Core\Backend();
            if (in_array($command, ['create', 'activate'], true)) {
                $source = (string)($this->request->getPost('source') ?? '');
                if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $source) ||
                    substr($source, -9) === '-localduo') {
                    return ['status' => 'failed', 'message' => 'Select a valid source theme'];
                }
            }
            $output = trim($backend->configdpRun(
                'localduo theme' . $command,
                isset($source) ? [$source] : []
            ));
            $result = json_decode($output, true);
            if (is_array($result) && isset($result['status'], $result['message'])) {
                return $result;
            }
            // Do not surface raw configd output or PHP errors in the browser.
            syslog(LOG_ERR, 'LocalDuo: theme ' . $command . ' returned invalid backend output');
            return ['status' => 'failed', 'message' =>
                'Theme operation could not complete. Check the system log or run configctl localduo theme' . $command . '.'];

        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => 'Theme operation failed'];
        }
    }
    public function themestatusAction(): array { return $this->themeAction('status'); }
    public function themecreateAction(): array { return $this->themeAction('create'); }
    public function themeactivateAction(): array { return $this->themeAction('activate'); }
    public function themerestoreAction(): array { return $this->themeAction('restore'); }
    public function themecleanupAction(): array { return $this->themeAction('cleanup'); }
}
