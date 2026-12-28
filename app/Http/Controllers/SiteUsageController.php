<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\BillingService;
use App\Services\ServiceUsageService;
use App\Services\SiteAddonService;
use App\Services\SiteUsageReport;
use App\Services\UsageService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteUsageController extends Controller
{
    public function __construct(
        private readonly SiteUsageReport $report,
        private readonly SiteAddonService $addons,
        private readonly BillingService $billing,
        private readonly UsageService $usage,
        private readonly ServiceUsageService $services,
    ) {}

    public function show(Request $request, string $slug): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        $this->usage->refreshIfStale($site);
        $report = $this->report->build($site, SiteUsageReport::range($request->input('days')));
        $user = $request->user();
        $server = $report['server'];

        // Add-ons bought under the old per-site plans keep billing until the owner removes them: they are listed
        // with a way to remove them, and nothing here sells more.
        $legacyAddons = [];
        foreach ([SiteAddonService::STORAGE, SiteAddonService::VISITORS] as $addon) {
            $blocks = $this->addons->blocks($site, $addon);
            if ($blocks > 0) {
                $legacyAddons[$addon] = [
                    'blocks' => $blocks,
                    'label' => $this->addons->blockLabel($addon),
                    'price_pence' => $blocks * config()->integer("lifna.{$addon}.block_price_pence"),
                    'removal_blocked' => $this->addons->removalBlockedReason($site, $addon),
                ];
            }
        }

        return view('sites.usage', [
            'site' => $site,
            'report' => $report,
            'services' => $this->services->report($site, $serviceRange = ServiceUsageService::range($request->input('services'))),
            'serviceRange' => $serviceRange,
            // Only a server the person's team owns has a capacity page they can open.
            'capacityServer' => $server instanceof Server && $user instanceof User && $server->isOwnedBy($user) ? $server : null,
            'legacyAddons' => $legacyAddons,
            // Bunny bandwidth past the included amount is billed as it is used, so the estimate stays visible.
            'cdnEstimate' => $site->hasBunnyCdn() ? $this->billing->getCdnBillingEstimate($site) : null,
        ]);
    }
}
