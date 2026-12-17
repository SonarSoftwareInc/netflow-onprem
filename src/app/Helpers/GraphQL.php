<?php

namespace App\Helpers;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Config;
use Psr\Http\Message\ResponseInterface;
use stdClass;

class GraphQL
{
    public ?Client $client = null;

    /**
     * @param callable|null $handler Guzzle handler that sends the requests, Guzzle's default when null
     */
    public function __construct(?callable $handler = null)
    {
        $this->client = new Client([
            "handler" => $handler,
            "base_uri" => Config::get("sonar.url") . "/api/graphql",
            "timeout" => 60,
            "headers" => [
                "Accept" => "application/json",
                "Authorization" => "Bearer " . Config::get("sonar.token"),
            ],
        ]);
    }

    public function post(array $request): ResponseInterface
    {
        return $this->client->post(
            "",
            [
              "json" => $request,
            ]
        );
    }
}
