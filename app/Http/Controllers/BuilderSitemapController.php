<?php

namespace App\Http\Controllers;

use App\Models\BuilderDisplayHome;
use App\Models\BuilderHouseLandPackage;
use App\Models\HomeDesign;
use App\Models\Organization;
use App\Support\Properties\PropertyWorkflow;
use Illuminate\Http\Response;

class BuilderSitemapController extends Controller
{
    public function __invoke(): Response
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $urls = collect();
        $builderFilter = fn ($query) => $query
            ->whereHas('organizationType', fn ($type) => $type->where('capability_profile', 'builder')->where('is_active', true))
            ->whereHas('builderProfile', fn ($profile) => $profile->where('is_published', true));

        Organization::query()->whereHas('organizationType', fn ($query) => $query->where('capability_profile', 'builder')->where('is_active', true))
            ->whereHas('builderProfile', fn ($query) => $query->where('is_published', true))
            ->get(['id', 'slug', 'updated_at'])
            ->each(fn (Organization $builder) => $urls->push([$baseUrl . '/builder/' . rawurlencode($builder->slug), $builder->updated_at]));

        HomeDesign::query()->where('status', PropertyWorkflow::STATUS_PUBLISHED)->whereHas('organization', $builderFilter)
            ->get(['id', 'slug', 'updated_at'])
            ->each(fn (HomeDesign $design) => $urls->push([$baseUrl . '/home-design/' . rawurlencode($design->slug ?: $design->id), $design->updated_at]));

        BuilderDisplayHome::query()->where('status', 'published')->where('is_temporarily_closed', false)->whereHas('organization', $builderFilter)
            ->where(fn ($query) => $query->whereNull('home_design_id')->orWhereHas('homeDesign', fn ($design) => $design->where('status', PropertyWorkflow::STATUS_PUBLISHED)))
            ->get(['id', 'slug', 'updated_at'])
            ->each(fn (BuilderDisplayHome $home) => $urls->push([$baseUrl . '/display-home/' . rawurlencode($home->slug ?: $home->id), $home->updated_at]));

        BuilderHouseLandPackage::query()->where('status', 'published')->whereIn('availability_status', ['available', 'reserved'])->whereHas('organization', $builderFilter)
            ->where(fn ($query) => $query->whereNull('home_design_id')->orWhereHas('homeDesign', fn ($design) => $design->where('status', PropertyWorkflow::STATUS_PUBLISHED)))
            ->where(fn ($query) => $query->whereNull('land_property_listing_id')->orWhereHas('landPropertyListing', fn ($land) => $land->where('status', PropertyWorkflow::STATUS_PUBLISHED)->whereNotIn('transaction_status', ['sold', 'leased', 'withdrawn', 'unavailable'])))
            ->get(['id', 'slug', 'updated_at'])
            ->each(fn (BuilderHouseLandPackage $package) => $urls->push([$baseUrl . '/house-land-package/' . rawurlencode($package->slug ?: $package->id), $package->updated_at]));

        $xml = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'];
        foreach ($urls->unique(fn (array $url): string => $url[0]) as [$url, $updatedAt]) {
            $xml[] = '<url><loc>' . e($url) . '</loc><lastmod>' . optional($updatedAt)->toAtomString() . '</lastmod></url>';
        }
        $xml[] = '</urlset>';

        return response(implode('', $xml), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
