<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';

class ErpApiClient
{
    private string $baseUrl;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = ErpApiConfig::getBaseUrl();
        $this->timeout = ErpApiConfig::getTimeout();

        if ($this->baseUrl === '') {
            throw new RuntimeException(
                'ERP API Base URL is not configured.'
            );
        }
    }

    /**
     * Send HTTP request to ERP API.
     *
     * @param string $method HTTP method (GET, POST)
     * @param string $endpoint ERP API endpoint
     * @param array|null $payload Request body
     * @param string|null $accessToken User ERP access token
     *
     * @return array Decoded JSON response
     */
    public function request(
        string $method,
        string $endpoint,
        ?array $payload = null,
        ?string $accessToken = null
    ): array {

        $method = strtoupper(trim($method));

        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException(
                'Unsupported HTTP method.'
            );
        }

        if (
            $endpoint === '' ||
            $endpoint[0] !== '/' ||
            str_contains($endpoint, '://')
        ) {
            throw new InvalidArgumentException(
                'Invalid ERP API endpoint.'
            );
        }

        if (
            $method === 'POST' &&
            $payload === null
        ) {
            throw new InvalidArgumentException(
                'POST request requires a payload.'
            );
        }

        if (
            $accessToken !== null &&
            trim($accessToken) === ''
        ) {
            throw new InvalidArgumentException(
                'ERP access token cannot be empty.'
            );
        }

        $url = $this->baseUrl . $endpoint;

        $headers = [
            'Accept: application/json',
            'Content-Type: application/json'
        ];

        if ($accessToken !== null) {
            $headers[] = 'Authorization: Bearer ' . $accessToken;
        }

        $curl = curl_init();

        if ($curl === false) {
            throw new RuntimeException(
                'Unable to initialize cURL.'
            );
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ];

        if ($method === 'POST') {
            try {
                $jsonPayload = json_encode(
                    $payload,
                    JSON_UNESCAPED_UNICODE |
                        JSON_THROW_ON_ERROR
                );
            } catch (JsonException $e) {
                curl_close($curl);

                throw new InvalidArgumentException(
                    'Invalid JSON request payload.',
                    0,
                    $e
                );
            }

            $options[CURLOPT_POSTFIELDS] = $jsonPayload;
        }

        curl_setopt_array($curl, $options);

        $response = curl_exec($curl);
        $curlError = curl_error($curl);
        $httpStatus = (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        curl_close($curl);

        if ($response === false) {
            error_log(
                '[ERP API Connection Error] ' . $curlError
            );

            throw new RuntimeException(
                'Unable to connect to ERP API.'
            );
        }

        try {
            $decodedResponse = json_decode(
                $response,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            error_log(
                '[ERP API Invalid JSON] HTTP ' . $httpStatus
            );

            throw new RuntimeException(
                'ERP API returned an invalid JSON response.',
                $httpStatus,
                $e
            );
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            error_log(
                '[ERP API HTTP Error] HTTP ' . $httpStatus
            );

            throw new RuntimeException(
                'ERP API request failed with HTTP ' . $httpStatus,
                $httpStatus
            );
        }

        if (!is_array($decodedResponse)) {
            throw new RuntimeException(
                'ERP API response format is invalid.'
            );
        }

        return $decodedResponse;
    }

    public function get(
        string $endpoint,
        ?string $accessToken = null
    ): array {
        return $this->request(
            'GET',
            $endpoint,
            null,
            $accessToken
        );
    }

    public function post(
        string $endpoint,
        array $payload,
        ?string $accessToken = null
    ): array {
        return $this->request(
            'POST',
            $endpoint,
            $payload,
            $accessToken
        );
    }
}
