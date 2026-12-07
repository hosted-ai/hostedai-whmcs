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

        // ── 3b. WHMCS sub-users need the "Perform Single Sign-On" permission ─
        // The ownership check above sees the client account, not the signed-in WHMCS user;
        // a sub-user limited to e.g. invoices must not get the owner's hosted·ai sign-in.
        if (!hostedaiUserMaySso((int) $service->userid)) {
            http_response_code(403);
            logActivity("hostedai OTL: user without SSO permission on client {$service->userid} "
                . "requested a login link for service {$serviceId} — denied");
            echo json_encode([
                'success' => false,
                'message' => 'You do not have permission to sign in to this service.',
            ]);
            return;
        }

        $product = Capsule::table('tblproducts')->where('id', $service->packageid)->first();
        if ($product && !empty($product->configoption7)) {
            $staticLoginUrl = $product->configoption7;
        }

        // ── 4. Resolve the hosted·ai identity bound to this service ─────────
        // The login email is the one bound at provisioning (mod_hostdaiteam_details.hai_email),
        // NOT the client's current WHMCS email: a client can edit that to anyone's address,
        // including another member of their own team.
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

        $teamId     = $helper->getServiceTeamId($serviceId, $service->packageid);
        $detail     = Capsule::table('mod_hostdaiteam_details')->where('sid', $serviceId)->first();
        $boundEmail = (string) ($detail->hai_email ?? '');
        if ($detail && (string) $detail->uid !== (string) $service->userid) {
            // Service moved to another client: the bound hosted·ai user belongs to the old owner.
            logActivity("hostedai OTL: service {$serviceId} now belongs to client {$service->userid} but was "
                . "provisioned for client {$detail->uid} — refused; an admin must re-assign the hosted·ai "
                . "identity (mod_hostdaiteam_details.uid / hai_email)");
            echo json_encode([
                'success' => false,
                'message' => 'Unable to generate secure login link. Please contact support.',
                'fallback_url' => $staticLoginUrl,
            ]);
            return;
        }
        if ($teamId === '') {
            echo json_encode([
                'success' => false,
                'message' => 'Service is not provisioned',
                'fallback_url' => $staticLoginUrl,
            ]);
            return;
        }

        $loginEmail = $boundEmail;
        if ($loginEmail === '') {
            // Provisioned before the binding existed. The identity comes from the team itself
            // (the member created together with the team) and must also match the client's
            // email; anything else needs an admin to set hai_email.
            $clientEmail = (string) Capsule::table('tblclients')->where('id', $service->userid)->value('email');
            $teamMember  = $helper->provisionedMember($teamId);
            $teamEmail   = $teamMember ? (string) ($teamMember->user->email ?? '') : '';
            if ($teamEmail === '' || strcasecmp($teamEmail, $clientEmail) !== 0) {
                logActivity("hostedai OTL: service {$serviceId} has no bound hosted·ai email and the client "
                    . "email does not match the team's original admin — refused; an admin must set "
                    . "mod_hostdaiteam_details.hai_email for this service");
                echo json_encode([
                    'success' => false,
                    'message' => 'Unable to generate secure login link. Please contact support.',
                    'fallback_url' => $staticLoginUrl,
                ]);
                return;
            }
            $loginEmail = $teamEmail;
        }

        // ── 5. Team-scoped sign-in link ──────────────────────────────────────
        $otlResponse = $helper->createTeamLoginLink($loginEmail, $teamId);

        if ($otlResponse && in_array((int) $otlResponse['httpcode'], [200, 201], true) && isset($otlResponse['result']->url)) {
            if ($boundEmail === '' && $detail) {
                // First successful legacy login: bind the verified team member's email.
                Capsule::table('mod_hostdaiteam_details')->where('sid', $serviceId)
                    ->update(['hai_email' => $loginEmail, 'updated_at' => date('Y-m-d H:i:s')]);
                $helper->recordIdentity((int) $service->userid, (int) $service->server, $loginEmail,
                    isset($teamMember) && $teamMember ? (string) ($teamMember->user->id ?? '') : '');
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

/**
 * May the signed-in WHMCS user sign in to this client's services? Account owner, an admin
 * using "Login as Client", or a sub-user granted "productsso". WHMCS < 8 has no sub-users.
 */
function hostedaiUserMaySso($clientId)
{
    if (!class_exists('\\WHMCS\\Authentication\\CurrentUser')) {
        return true;
    }
    $current = new \WHMCS\Authentication\CurrentUser();
    if ($current->isMasqueradingAdmin()) {
        return true;
    }
    $user = $current->user();
    if (!$user) {
        return false;
    }
    $link = Capsule::table('tblusers_clients')
        ->where('auth_user_id', $user->id)
        ->where('client_id', $clientId)
        ->first();
    if (!$link) {
        return false;
    }
    if ((int) $link->owner === 1) {
        return true;
    }
    return in_array('productsso', array_map('trim', explode(',', (string) $link->permissions)), true);
}
