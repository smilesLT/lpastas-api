<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class GeocodingService
{
    private const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {}

    public function geocode(string $address): array
    {
        $response = $this->httpClient->request('GET', self::NOMINATIM_URL, [
            'query' => [
                'q' => $address,
                'format' => 'json',
                'limit' => 1,
            ],
            'headers' => [
                'User-Agent' => 'WarehouseAPI/1.0',
            ],
        ]);

        $data = $response->toArray();

        if (empty($data)) {
            throw new \RuntimeException(sprintf('Could not geocode address: "%s"', $address));
        }

        return [
            'latitude' => (float) $data[0]['lat'],
            'longitude' => (float) $data[0]['lon'],
        ];
    }
}
