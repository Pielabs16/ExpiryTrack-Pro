<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Auth\{AuthManager, TenantContext};
use App\Services\Payment\MarzPayGateway;
use App\Services\AuditService;
use App\Support\Session;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Ramsey\Uuid\Uuid;
use Twig\Environment as Twig;

final class BillingController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly Twig          $twig,
        private readonly Session       $session,
        private readonly TenantContext $tenant,
        private readonly AuditService  $audit,
    ) {}

    // ── Billing overview ──────────────────────────────────────────────────────

    public function index(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $org  = $request->getAttribute('organization');
        $orgId = (int) $org['id'];

        $subscription = $this->db->fetchAssociative(
            "SELECT s.*, p.name AS plan_name, p.price_monthly, p.price_annual,
                    p.max_users, p.max_products, p.max_batches, p.features
             FROM subscriptions s
             JOIN plans p ON p.id = s.plan_id
             WHERE s.organization_id = ?
             ORDER BY s.id DESC LIMIT 1",
            [$orgId]
        );

        $current_usage = [
            'users'    => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM users WHERE organization_id = ? AND deleted_at IS NULL AND status != 'suspended'",
                [$orgId]
            ),
            'products' => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM products WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL",
                [$orgId]
            ),
            'batches'  => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status = 'active'",
                [$orgId]
            ),
        ];

        $invoices = $this->db->fetchAllAssociative(
            "SELECT * FROM invoices WHERE organization_id = ? ORDER BY created_at DESC LIMIT 5",
            [$orgId]
        );

        $html = $this->twig->render('billing/index.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'subscription'        => $subscription,
            'current_usage'       => $current_usage,
            'invoices'            => $invoices,
            'unread_notifications'=> 0,
            'current_route'       => 'billing.index',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Plans listing ─────────────────────────────────────────────────────────

    public function plans(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $org  = $request->getAttribute('organization');

        $plans = $this->db->fetchAllAssociative(
            "SELECT * FROM plans WHERE is_active = 1 ORDER BY sort_order ASC"
        );

        $current_subscription = $this->db->fetchAssociative(
            "SELECT * FROM subscriptions WHERE organization_id = ? ORDER BY id DESC LIMIT 1",
            [(int) $org['id']]
        );

        $html = $this->twig->render('billing/plans.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'plans'               => $plans,
            'current_subscription'=> $current_subscription,
            'unread_notifications'=> 0,
            'current_route'       => 'billing.plans',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Subscribe (creates invoice + subscription) ────────────────────────────

    public function subscribe(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];
        $body  = (array) $request->getParsedBody();

        $planId = (int) ($body['plan_id'] ?? 0);
        $cycle  = $body['billing_cycle'] === 'annual' ? 'annual' : 'monthly';

        $plan = $this->db->fetchAssociative("SELECT * FROM plans WHERE id = ? AND is_active = 1", [$planId]);
        if (! $plan) {
            $this->session->flash('error', 'Invalid plan selected.');
            return $response->withHeader('Location', '/billing/plans')->withStatus(302);
        }

        $this->db->beginTransaction();
        try {
            $amount = $cycle === 'annual' ? (float) $plan['price_annual'] : (float) $plan['price_monthly'];
            $periodStart = date('Y-m-d');
            $periodEnd   = $cycle === 'annual'
                ? date('Y-m-d', strtotime('+1 year'))
                : date('Y-m-d', strtotime('+1 month'));

            // Cancel existing active subscription
            $this->db->executeStatement(
                "UPDATE subscriptions SET status = 'cancelled', updated_at = NOW() WHERE organization_id = ? AND status IN ('active','trialing')",
                [$orgId]
            );

            // Create subscription
            $this->db->insert('subscriptions', [
                'organization_id'      => $orgId,
                'plan_id'              => $planId,
                'billing_cycle'        => $cycle,
                'status'               => 'active',
                'current_period_start' => $periodStart,
                'current_period_end'   => $periodEnd,
                'created_at'           => date('Y-m-d H:i:s'),
                'updated_at'           => date('Y-m-d H:i:s'),
            ]);
            $subId = (int) $this->db->lastInsertId();

            // Generate invoice number
            $year    = date('Y');
            $seq     = (int) $this->db->fetchOne("SELECT COUNT(*) + 1 FROM invoices WHERE YEAR(created_at) = ?", [$year]);
            $invoiceNumber = sprintf('INV-%s-%04d', $year, $seq);
            $invUuid = Uuid::uuid4()->toString();

            $this->db->insert('invoices', [
                'organization_id' => $orgId,
                'subscription_id' => $subId,
                'uuid'            => $invUuid,
                'invoice_number'  => $invoiceNumber,
                'amount'          => $amount,
                'currency'        => $plan['currency'] ?? 'UGX',
                'status'          => 'open',
                'due_date'        => date('Y-m-d', strtotime('+7 days')),
                'period_start'    => $periodStart,
                'period_end'      => $periodEnd,
                'notes'           => $plan['name'] . ' plan — ' . ucfirst($cycle) . ' billing',
                'created_at'      => date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);

            $this->db->commit();

            $this->audit->log(
                'subscription.created',
                'subscriptions', $subId, null,
                ['plan' => $plan['name'], 'cycle' => $cycle, 'amount' => $amount],
                (int) $user['id']
            );

            $this->session->flash('success', "Subscribed to {$plan['name']}. Please pay your invoice to activate.");
            return $response->withHeader('Location', "/billing/invoices/{$invUuid}")->withStatus(302);

        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->session->flash('error', 'Could not create subscription. Try again.');
            return $response->withHeader('Location', '/billing/plans')->withStatus(302);
        }
    }

    // ── Initiate payment for invoice ──────────────────────────────────────────

    public function pay(Request $request, Response $response, array $args): Response
    {
        $user    = $request->getAttribute('user');
        $org     = $request->getAttribute('organization');
        $orgId   = (int) $org['id'];
        $body    = (array) $request->getParsedBody();
        $invUuid = $args['invoice'];

        $invoice = $this->db->fetchAssociative(
            "SELECT * FROM invoices WHERE uuid = ? AND organization_id = ? AND status = 'open'",
            [$invUuid, $orgId]
        );

        if (! $invoice) {
            $this->session->flash('error', 'Invoice not found or already paid.');
            return $response->withHeader('Location', '/billing')->withStatus(302);
        }

        $phone  = preg_replace('/\D/', '', (string) ($body['phone_number'] ?? ''));
        if (! $phone) {
            $this->session->flash('error', 'Phone number is required for Mobile Money payment.');
            return $response->withHeader('Location', "/billing/invoices/{$invUuid}")->withStatus(302);
        }

        // Create payment record (gateway call happens via queue)
        $gatewayRef = Uuid::uuid4()->toString();
        $this->db->insert('payments', [
            'organization_id'   => $orgId,
            'invoice_id'        => (int) $invoice['id'],
            'gateway'           => 'marzpay',
            'gateway_reference' => $gatewayRef,
            'amount'            => $invoice['amount'],
            'currency'          => $invoice['currency'],
            'payment_method'    => 'mobile_money',
            'phone_number'      => $phone,
            'status'            => 'pending',
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        // Queue the payment initiation job
        $this->db->insert('jobs', [
            'queue'        => 'default',
            'payload'      => json_encode([
                'handler' => \App\Jobs\VerifyPaymentJob::class,
                'data'    => ['gateway_reference' => $gatewayRef],
            ]),
            'status'       => 'pending',
            'attempts'     => 0,
            'max_attempts' => 3,
            'available_at' => date('Y-m-d H:i:s'),
            'created_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->audit->log('payment.initiated', 'invoices', (int) $invoice['id'], null,
            ['amount' => $invoice['amount'], 'gateway_reference' => $gatewayRef],
            (int) $user['id']
        );

        $this->session->flash('success', 'Payment initiated. You will receive an SMS prompt to confirm. Refresh shortly to check status.');
        return $response->withHeader('Location', "/billing/invoices/{$invUuid}")->withStatus(302);
    }

    // ── Invoice list ──────────────────────────────────────────────────────────

    public function invoices(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];

        $invoices = $this->db->fetchAllAssociative(
            "SELECT i.*, p.name AS plan_name
             FROM invoices i
             JOIN subscriptions s ON s.id = i.subscription_id
             JOIN plans p ON p.id = s.plan_id
             WHERE i.organization_id = ?
             ORDER BY i.created_at DESC",
            [$orgId]
        );

        $html = $this->twig->render('billing/invoices.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'invoices'            => $invoices,
            'unread_notifications'=> 0,
            'current_route'       => 'billing.invoices',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Single invoice (printable) ────────────────────────────────────────────

    public function invoice(Request $request, Response $response, array $args): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];

        $invoice = $this->db->fetchAssociative(
            "SELECT i.*, p.name AS plan_name, p.slug AS plan_slug,
                    p.price_monthly, p.price_annual, p.features,
                    s.billing_cycle, s.current_period_start, s.current_period_end
             FROM invoices i
             JOIN subscriptions s ON s.id = i.subscription_id
             JOIN plans p ON p.id = s.plan_id
             WHERE i.uuid = ? AND i.organization_id = ?",
            [$args['uuid'], $orgId]
        );

        if (! $invoice) {
            $response->getBody()->write('Invoice not found.');
            return $response->withStatus(404);
        }

        $payments = $this->db->fetchAllAssociative(
            "SELECT * FROM payments WHERE invoice_id = ? ORDER BY created_at DESC",
            [(int) $invoice['id']]
        );

        $html = $this->twig->render('billing/invoice.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'invoice'             => $invoice,
            'payments'            => $payments,
            'unread_notifications'=> 0,
            'current_route'       => 'billing.invoice',
        ]);
        $response->getBody()->write($html);
        return $response;
    }
}
