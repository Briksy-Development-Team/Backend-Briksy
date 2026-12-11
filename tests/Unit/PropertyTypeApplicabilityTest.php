<?php

namespace Tests\Unit;

use App\Models\PropertyType;
use App\Support\Properties\PropertyTypeApplicability;
use PHPUnit\Framework\TestCase;

class PropertyTypeApplicabilityTest extends TestCase
{
    public function test_office_does_not_use_residential_measurements(): void
    {
        $type = new PropertyType(['slug' => 'office', 'category' => 'commercial']);

        $this->assertNotContains('bedroom_option', PropertyTypeApplicability::measurements($type));
        $this->assertNotContains('bathroom_option', PropertyTypeApplicability::measurements($type));
        $this->assertContains('floor_area_sqm', PropertyTypeApplicability::measurements($type));
        $this->assertContains('car_space_option', PropertyTypeApplicability::measurements($type));
    }

    public function test_vacant_land_only_uses_land_measurement(): void
    {
        $type = new PropertyType(['slug' => 'land', 'category' => 'residential']);

        $this->assertSame(['land_area_sqm'], PropertyTypeApplicability::measurements($type));
    }

    public function test_house_keeps_residential_measurements(): void
    {
        $type = new PropertyType(['slug' => 'house', 'category' => 'residential']);

        $this->assertContains('bedroom_option', PropertyTypeApplicability::measurements($type));
        $this->assertContains('bathroom_option', PropertyTypeApplicability::measurements($type));
        $this->assertContains('land_area_sqm', PropertyTypeApplicability::measurements($type));
    }
}
