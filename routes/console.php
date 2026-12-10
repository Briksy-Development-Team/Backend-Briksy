<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Console\Scheduling\Schedule;
use App\Models\AuctionCalendarEvent;
use App\Services\NotificationService;
use App\Models\BuilderProject;
use App\Models\HomeDesign;
use App\Models\BuilderEnquiry;
use App\Models\Media;
use App\Models\MarketingReel;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('briksy:sync-admin-role {email=admin@example.com} {--strip-super-admin : Remove the super_admin role if present}', function () {
    $email = (string) $this->argument('email');
    $stripSuperAdmin = (bool) $this->option('strip-super-admin');

    $user = User::query()->where('email', $email)->first();

    if (!$user) {
        $this->error("User not found: {$email}");

        return self::FAILURE;
    }

    $adminRole = Role::query()->firstOrCreate(
        ['name' => 'admin'],
        ['scope' => 'global', 'is_system' => true]
    );

    $superAdminRole = Role::query()->firstOrCreate(
        ['name' => 'super_admin'],
        ['scope' => 'global', 'is_system' => true]
    );

    DB::transaction(function () use ($user, $adminRole, $superAdminRole, $stripSuperAdmin): void {
        $user->roles()->syncWithoutDetaching([
            $adminRole->id => [
                'id' => (string) Str::uuid(),
                'organization_id' => $user->organization_id,
            ],
        ]);

        if ($stripSuperAdmin) {
            $user->roles()->detach($superAdminRole->id);
        }
    });

    $user->load('roles');

    $this->info(sprintf(
        'Normalized %s. Roles now: %s',
        $email,
        $user->roles->pluck('name')->join(', ')
    ));

    return self::SUCCESS;
})->purpose('Normalize a user to the admin role and optionally remove super_admin.');

Artisan::command('briksy:send-auction-reminders', function (NotificationService $notifications) {
    $reminders = ['P-7D' => 7 * 24 * 60, 'P-3D' => 3 * 24 * 60, 'P-1D' => 24 * 60, 'PT1H' => 60, 'PT0S' => 0];
    $sent = 0;

    AuctionCalendarEvent::query()->with(['propertyListing', 'propertyListing.organization'])
        ->whereBetween('starts_at', [now(), now()->addDays(8)])
        ->chunkById(100, function ($events) use ($reminders, $notifications, &$sent): void {
            foreach ($events as $event) {
                foreach ($reminders as $code => $minutes) {
                    $target = $event->starts_at->copy()->subMinutes($minutes);
                    if ($target->between(now()->subMinute(), now())) {
                        $user = User::query()->find($event->user_id);
                        if (!$user) {
                            continue;
                        }
                        $label = $minutes === 0
                            ? 'Auction starts today'
                            : ($minutes === 60 ? 'Auction starts in 1 hour' : 'Auction reminder: ' . intdiv($minutes, 1440) . ' days to go');
                        $payload = $notifications->buildPayload(
                            'auction_reminder',
                            $label,
                            "{$event->title} is scheduled for {$event->starts_at->timezone(config('app.timezone'))->format('j M Y, g:i A')}.",
                            'auction_calendar_event',
                            $event->id,
                            '/property/' . $event->property_listing_id,
                        );
                        $payload['dedupe_key'] = $event->id . ':' . $code;
                        $notifications->notifyUser(
                            $user,
                            $payload,
                            'Auction reminder: ' . $event->title,
                            'View auction'
                        );
                        $sent++;
                    }
                }
            }
        });

    $this->info("Processed {$sent} auction reminder(s).");
})->purpose('Send scheduled Briksy auction calendar reminders.');

Artisan::command('briksy:send-builder-follow-up-reminders', function (NotificationService $notifications) {
    $sent = 0;
    BuilderEnquiry::query()
        ->with(['organization', 'assignedTo'])
        ->whereNotNull('follow_up_at')
        ->where('follow_up_at', '<=', now())
        ->whereNotIn('status', ['converted', 'closed', 'lost'])
        ->chunkById(100, function ($enquiries) use ($notifications, &$sent): void {
            foreach ($enquiries as $enquiry) {
                $followUpKey = optional($enquiry->follow_up_at)->utc()->format('Y-m-d\\TH:i:s\\Z');
                $payload = $notifications->buildPayload(
                    'builder_enquiry_follow_up_due',
                    'Builder enquiry follow-up due',
                    sprintf('Follow up with %s about their %s enquiry.', $enquiry->name, str_replace('_', ' ', (string) $enquiry->enquiry_type)),
                    BuilderEnquiry::class,
                    $enquiry->id,
                    '/admin/builder-enquiries',
                    'high',
                    null,
                    $enquiry->organization_id,
                );
                $payload['dedupe_key'] = 'builder-enquiry-follow-up:' . $enquiry->id . ':' . $followUpKey;
                if ($enquiry->assignedTo) {
                    $notifications->notifyUser($enquiry->assignedTo, $payload, 'Builder enquiry follow-up due', 'Open enquiries');
                } else {
                    $notifications->notifyAdminsForOrganisation($enquiry->organization_id, $payload, 'Builder enquiry follow-up due', 'Open enquiries');
                }
                $sent++;
            }
        });

    $this->info("Processed {$sent} builder follow-up reminder(s).");
})->purpose('Notify permitted builder staff about due enquiry follow-ups.');

Artisan::command('briksy:builder-project-audit {--organization= : Limit the audit to one organisation UUID} {--apply : Create draft Home Designs only for confidently classified legacy records} {--json : Print machine-readable output}', function () {
    $query = BuilderProject::query()->withCount('media')->with('organization')->orderBy('id');
    if ($this->option('organization')) {
        $query->where('organization_id', (string) $this->option('organization'));
    }

    $physicalKeywords = ['development', 'townhouse', 'apartment', 'estate', 'construction', 'project', 'multi-unit'];
    $designKeywords = ['design', 'home', 'house', 'floorplan', 'floor plan', 'model', 'range'];
    $results = [];

    $query->get()->each(function (BuilderProject $project) use (&$results, $physicalKeywords, $designKeywords): void {
        $type = strtolower(trim((string) $project->project_type));
        $classification = 'needs_review';
        $reason = 'The legacy project type is missing or ambiguous.';
        if ($type !== '' && collect($physicalKeywords)->contains(fn (string $keyword): bool => str_contains($type, $keyword))) {
            $classification = 'physical_project';
            $reason = 'Project type indicates a physical development or construction project.';
        } elseif ($type !== '' && collect($designKeywords)->contains(fn (string $keyword): bool => str_contains($type, $keyword))) {
            $classification = 'candidate_home_design';
            $reason = 'Project type indicates a reusable home design or model catalogue entry.';
        }

        $results[] = [
            'legacy_project_id' => $project->id,
            'organization_id' => $project->organization_id,
            'organization' => $project->organization?->name,
            'name' => $project->name,
            'project_type' => $project->project_type,
            'classification' => $classification,
            'reason' => $reason,
            'media_count' => (int) $project->media_count,
            'existing_home_design_id' => HomeDesign::query()->where('organization_id', $project->organization_id)->where('reference', 'legacy-project:' . $project->id)->value('id'),
        ];
    });

    if ($this->option('apply')) {
        foreach ($results as &$result) {
            if ($result['classification'] !== 'candidate_home_design' || $result['existing_home_design_id']) {
                continue;
            }
            $project = BuilderProject::query()->find($result['legacy_project_id']);
            if (!$project) {
                continue;
            }
            $slugBase = Str::slug($project->name) ?: 'home-design';
            $slug = $slugBase;
            $counter = 2;
            while (HomeDesign::query()->where('organization_id', $project->organization_id)->where('slug', $slug)->exists()) {
                $slug = $slugBase . '-' . $counter++;
            }
            $design = HomeDesign::query()->create([
                'organization_id' => $project->organization_id,
                'created_by' => $project->created_by,
                'name' => $project->name,
                'reference' => 'legacy-project:' . $project->id,
                'slug' => $slug,
                'status' => 'draft',
                'short_description' => $project->description,
                'description' => $project->description,
                'features' => $project->features,
                'service_areas' => array_values(array_filter([$project->state, $project->location])),
            ]);
            $result['existing_home_design_id'] = $design->id;
            $result['created_home_design_id'] = $design->id;
            $legacyMedia = Media::query()->where('builder_project_id', $project->id)->get();
            foreach ($legacyMedia as $media) {
                $copy = $media->replicate(['id', 'created_at', 'updated_at', 'deleted_at']);
                $copy->forceFill([
                    'builder_project_id' => null,
                    'home_design_id' => $design->id,
                    'builder_profile_id' => null,
                    'builder_display_home_id' => null,
                    'builder_house_land_package_id' => null,
                    'property_listing_id' => null,
                ])->save();
            }
            $legacyReels = MarketingReel::query()->where('organization_id', $project->organization_id)->where('model_type', BuilderProject::class)->where('model_id', $project->id)->get();
            foreach ($legacyReels as $reel) {
                $copy = $reel->replicate(['id', 'created_at', 'updated_at', 'deleted_at']);
                $copy->forceFill(['model_type' => HomeDesign::class, 'model_id' => $design->id])->save();
            }
            $result['media_action'] = $legacyMedia->isEmpty() ? 'none' : 'cloned_to_home_design_and_retained_on_legacy_project';
            $result['media_migrated_count'] = $legacyMedia->count();
            $result['reels_migrated_count'] = $legacyReels->count();
        }
        unset($result);
    }

    if ($this->option('json')) {
        $this->line(json_encode(['dry_run' => !$this->option('apply'), 'records' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    } else {
        $this->table(['Legacy ID', 'Name', 'Type', 'Classification', 'Media', 'Home Design'], collect($results)->map(fn (array $result): array => [$result['legacy_project_id'], $result['name'], $result['project_type'] ?: '—', $result['classification'], $result['media_count'], $result['created_home_design_id'] ?? $result['existing_home_design_id'] ?? '—'])->all());
        $this->info(($this->option('apply') ? 'Applied draft conversions for confident candidates.' : 'Dry run only; no records were changed.') . ' Ambiguous records remain available for review.');
    }

    return self::SUCCESS;
})->purpose('Audit legacy Builder Projects and optionally create non-destructive draft Home Designs for confident candidates.');

app(Schedule::class)->command('briksy:send-auction-reminders')->everyMinute();
app(Schedule::class)->command('briksy:send-builder-follow-up-reminders')->everyMinute();
