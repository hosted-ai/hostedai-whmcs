<?php
/**
 * ajax.php — OTL (One-Time Login) endpoint for the hosted·ai client area.
 *
 * SECURITY: this endpoint is reachable directly over HTTP, so it MUST
 * authenticate the caller and verify service ownership itself. It must never
 * trust a service id or email supplied in the request body for authorization.
 */

header('Content-Type: application/json');

// ── Bootstrap WHMCS ────────────────────────────────────────────────────────
if (!defined('WHMCS')) {
    // ajax.php lives at modules/servers/hostedai/lib/ — WHMCS root is 5 levels up.
    $initPath = dirname(__FILE__, 5) . '/init.php';
    if (!file_exists($initPath) && !empty($_SERVER['DOCUMENT_ROOT'])) {
        // Fallback for non-standard layouts (e.g. symlinked docroot).
        $initPath = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/init.php';
    }
    if (!file_exists($initPath)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Initialization error']);
        exit;
    }
    require_once $initPath;
}

use WHMCS\Module\Server\HosteDai\Helper;
use WHMCS\Database\Capsule;
use WHMCS\ClientArea;

// ── Method + action routing ─────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$action = $_POST['action'] ?? '';
if ($action !== 'generate_otl') {
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
    exit;
}

generateOTL();

function generateOTL()
{
    // Fallback login URL comes from the product config (set below), never from the request.
    $staticLoginUrl = '#';

    try {
        // ── 1. Require an authenticated client session ──────────────────────
        $ca = new ClientArea();
        if (!$ca->isLoggedIn()) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'message' => 'Please log in to continue.',
            ]);
            return;
        }
        $loggedInUserId = (int) ($ca->getUserID());

        // ── 1b. CSRF — the request must carry this session's WHMCS token ────
        $sentToken = (string) ($_POST['token'] ?? '');
        $expected  = function_exists('generate_token') ? (string) generate_token('plain') : '';
        if ($expected === '' || $sentToken === '' || !hash_equals($expected, $sentToken)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid or missing security token. Please reload the page.',
            ]);
            return;
        }

        // ── 2. Validate the requested service id ────────────────────────────
        $serviceId = (int) ($_POST['service_id'] ?? 0);
        if ($serviceId <= 0) {
            echo json_encode([
                'success' => false,
                'message' => 'Missing required parameters',
            ]);
            return;
        }

        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if (!$service) {
            echo json_encode([
                'success' => false,
                'message' => 'Service not found',
            ]);
            return;
        }

        // ── 3. Ownership check — the service must belong to the caller ───────
        // This is the core defense against IDOR: the caller may only generate
        // a login token for a service they own. The owner id comes from the
        // authenticated session, never from the request body.
        if ((int) $service->userid !== $loggedInUserId) {
            http_response_code(403);
            logActivity(
                "hostedai OTL: client {$loggedInUserId} attempted to access "
                . "service {$serviceId} owned by {$service->userid} — denied"
            );
            echo json_encode([
                'success' => false,
                'message' => 'You are not authorized to access this service.',
            ]);
            return;
        }

        $product = Capsule::table('tblproducts')->where('id', $service->packageid)->first();
        if ($product && !empty($product->configoption7)) {
            $staticLoginUrl = $product->configoption7;
        }

        // ── 4. Resolve the hosted·ai identity bound to this service ─────────
        // The login email is the one bound at provisioning (mod_hostdaiteam_details.hai_email),
        // NOT the client's current WHMCS email: a client can edit that to anyone's address.
        // Services provisioned before the binding existed use the client email once, and only
        // if the platform confirms it is an active member of the service's team.
        $server = Capsule::table('tblservers')->where('id', $service->server)->first();
        if (!$server) {
            echo json_encode([
                'success' => false,
                'message' => 'Server configuration not found',
                'fallback_url' => $staticLoginUrl,
            ]);
            return;
        }
        $helper = new Helper([
            'serverhostname' => $server->hostname,
            'serverpassword' => decrypt($server->password),
        ]);
        $helper->ensureWalletColumns();

        $teamId = $helper->getServiceTeamId($serviceId, $service->packageid);
        $detail = Capsule::table('mod_hostdaiteam_details')->where('sid', $serviceId)->first();
        $boundEmail = $detail->hai_email ?? '';
        $loginEmail = $boundEmail;
        if ($loginEmail === '') {
            $loginEmail = (string) Capsule::table('tblclients')->where('id', $service->userid)->value('email');
        }
        if ($teamId === '' || $loginEmail === '') {
            echo json_encode([
                'success' => false,
                'message' => 'Service is not provisioned',
                'fallback_url' => $staticLoginUrl,
            ]);
            return;
        }

        // ── 5. Team-scoped sign-in link ──────────────────────────────────────
        $otlResponse = $helper->createTeamLoginLink($loginEmail, $teamId);

        if ($otlResponse && in_array((int) $otlResponse['httpcode'], [200, 201], true) && isset($otlResponse['result']->url)) {
            if ($boundEmail === '' && $detail) {
                // First successful legacy login: bind the verified team member's email.
                Capsule::table('mod_hostdaiteam_details')->where('sid', $serviceId)
                    ->update(['hai_email' => $loginEmail, 'updated_at' => date('Y-m-d H:i:s')]);
            }
            echo json_encode([
                'success' => true,
                'login_url' => $otlResponse['result']->url,
                'message' => 'One-time login link generated successfully',
            ]);
        } else {
            logActivity('hostedai OTL: generation failed for service ' . $serviceId
                . ' (HTTP ' . (int) ($otlResponse['httpcode'] ?? 0) . ')');
            echo json_encode([
                'success' => false,
                'message' => 'Unable to generate secure login link. Using standard login.',
                'fallback_url' => $staticLoginUrl,
            ]);
        }

    } catch (Exception $e) {
        logActivity('hostedai OTL AJAX error: ' . $e->getMessage());
        echo json_encode([
            'success' => false,
            'message' => 'An error occurred. Using standard login.',
            'fallback_url' => $staticLoginUrl,
        ]);
    }
}
