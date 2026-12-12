<?php

namespace Database\Seeders;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PermissionSeeder::class,
            OrganizationTypeSeeder::class,
            DynamicIdSettingSeeder::class,
            AddonSeeder::class,
            ServiceSeeder::class,
            ServiceGroupSeeder::class,
            OrganizationSeeder::class,
            HomeDesignSeeder::class,
            SubscriptionPlanSeeder::class,
            UserSeeder::class,
            CategoryDemoDataSeeder::class,
            SeekerSeeder::class,
            SuperAdminSeeder::class,
            NotificationPreferenceSeeder::class,
            NotificationSeeder::class,
            CommerceModuleSeeder::class,
            PropertyListingSeeder::class,
            CommercialPropertySeeder::class,
            AuctionPropertySeeder::class,
        ]);
    }
}
