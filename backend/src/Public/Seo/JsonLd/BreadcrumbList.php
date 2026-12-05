<?php

declare(strict_types=1);

namespace App\Public\Seo\JsonLd;

final class BreadcrumbList
{
    /**
     * @param list<array{name: string, url: string}> $crumbs from the home page down to this page
     * @return array<string, mixed>
     */
    public static function build(array $crumbs): array
    {
        $items = [];
        foreach ($crumbs as $index => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ];
        }

        return ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }
}
