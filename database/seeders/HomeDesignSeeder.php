<?php

namespace Database\Seeders;

use App\Models\HomeDesign;
use App\Models\HomeDesignFacade;
use App\Models\HomeDesignInteriorOption;
use App\Models\HomeDesignVariant;
use App\Models\Organization;
use App\Support\Properties\PropertyWorkflow;
use Illuminate\Database\Seeder;

class HomeDesignSeeder extends Seeder
{
    public function run(): void
    {
        $organization = Organization::query()->where('slug', 'cornerstone-builders')->first();

        if (!$organization) {
            $this->command?->warn('HomeDesignSeeder skipped: Cornerstone Builders was not found.');
            return;
        }

        foreach ($this->designs() as $definition) {
            $design = HomeDesign::withTrashed()->updateOrCreate(
                ['organization_id' => $organization->id, 'slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'reference' => $definition['reference'],
                    'category' => $definition['category'],
                    'collection' => $definition['collection'],
                    'status' => PropertyWorkflow::STATUS_PUBLISHED,
                    'is_featured' => $definition['is_featured'],
                    'short_description' => $definition['short_description'],
                    'description' => $definition['description'],
                    'specifications' => $definition['specifications'],
                    'features' => $definition['features'],
                    'pricing' => $definition['pricing'],
                    'service_areas' => ['TAS', 'Hobart', 'Launceston'],
                    'verification_status' => 'verified',
                    'published_at' => now(),
                    'deleted_at' => null,
                ],
            );

            $design->restore();

            $variant = HomeDesignVariant::withTrashed()->updateOrCreate(
                ['home_design_id' => $design->id, 'reference' => $definition['variant']['reference']],
                [
                    'name' => $definition['variant']['name'],
                    'status' => 'active',
                    'specifications' => $definition['variant']['specifications'],
                    'pricing' => $definition['variant']['pricing'],
                    'minimum_lot_requirements' => $definition['variant']['minimum_lot_requirements'],
                    'floorplans' => [],
                    'deleted_at' => null,
                ],
            );
            $variant->restore();

            HomeDesignFacade::withTrashed()->updateOrCreate(
                ['home_design_id' => $design->id, 'name' => $definition['facade']['name']],
                [
                    'description' => $definition['facade']['description'],
                    'architectural_style' => $definition['facade']['architectural_style'],
                    'classification' => 'standard',
                    'additional_cost' => 0,
                    'images' => [$definition['facade']['image']],
                    'variant_ids' => [$variant->id],
                    'status' => 'active',
                    'is_primary' => true,
                    'deleted_at' => null,
                ],
            );

            foreach ($definition['interior_options'] as $option) {
                HomeDesignInteriorOption::withTrashed()->updateOrCreate(
                    ['home_design_id' => $design->id, 'category' => $option['category'], 'name' => $option['name']],
                    [
                        'description' => $option['description'],
                        'additional_cost' => $option['additional_cost'],
                        'variant_ids' => [$variant->id],
                        'status' => 'active',
                        'is_upgrade' => true,
                        'deleted_at' => null,
                    ],
                );
            }
        }

        $this->command?->info('Seeded published Cornerstone Builders home designs.');
    }

    private function designs(): array
    {
        $images = [
            'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1600607687939-ce8a6c25118c?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1600566753086-00f18fb6b3ea?auto=format&fit=crop&w=1200&q=80',
            'https://images.unsplash.com/photo-1600607687920-4e2a09cf159d?auto=format&fit=crop&w=1200&q=80',
        ];

        return [
            $this->design('harbour', 'Harbour', 'CB-HBR-01', 'Coastal Collection', $images[0], 3, 2, 2, 178, 485000),
            $this->design('wattle', 'Wattle', 'CB-WAT-02', 'Family Collection', $images[1], 4, 2, 2, 214, 559000),
            $this->design('oakmont', 'Oakmont', 'CB-OAK-03', 'Family Collection', $images[2], 4, 3, 2, 246, 625000),
            $this->design('cedar', 'Cedar', 'CB-CED-04', 'Signature Collection', $images[3], 5, 3, 2, 292, 699000),
        ];
    }

    private function design(string $slug, string $name, string $reference, string $collection, string $image, int $bedrooms, int $bathrooms, int $cars, int $area, int $price): array
    {
        return [
            'slug' => $slug,
            'name' => $name,
            'reference' => $reference,
            'category' => 'single-storey',
            'collection' => $collection,
            'is_featured' => true,
            'short_description' => "A considered {$name} home design for relaxed Australian living.",
            'description' => "The {$name} balances practical family spaces with a warm, light-filled layout. Choose a facade and interior upgrades to make the design your own.",
            'specifications' => [
                'bedrooms' => $bedrooms,
                'bathrooms' => $bathrooms,
                'car_spaces' => $cars,
                'storeys' => 1,
                'total_floor_area_sqm' => $area,
                'minimum_lot_width' => 12,
                'minimum_lot_depth' => 30,
                'minimum_lot_area_sqm' => 360,
            ],
            'features' => ['Open-plan living', 'Walk-in pantry', 'Covered alfresco', 'Energy-conscious design'],
            'pricing' => ['starting_price' => $price, 'currency' => 'AUD', 'pricing_status' => 'from'],
            'variant' => [
                'name' => 'Standard',
                'reference' => $reference . '-STD',
                'specifications' => ['bedrooms' => $bedrooms, 'bathrooms' => $bathrooms, 'car_spaces' => $cars, 'total_floor_area_sqm' => $area],
                'pricing' => ['base_price' => $price],
                'minimum_lot_requirements' => ['width_m' => 12, 'depth_m' => 30, 'area_sqm' => 360],
            ],
            'facade' => [
                'name' => 'Contemporary facade',
                'description' => 'A clean-lined facade with natural textures and generous glazing.',
                'architectural_style' => 'Contemporary',
                'image' => $image,
            ],
            'interior_options' => [
                ['category' => 'Kitchen', 'name' => 'Stone benchtop upgrade', 'description' => 'Durable engineered stone to the kitchen island and work surfaces.', 'additional_cost' => 4500],
                ['category' => 'Living', 'name' => 'Extended alfresco', 'description' => 'Extend the outdoor living area for entertaining.', 'additional_cost' => 8900],
            ],
        ];
    }
}
