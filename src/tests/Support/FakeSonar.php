<?php

namespace Tests\Support;

use Carbon\Carbon;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;

/**
 * An in-memory Sonar instance, used as the Guzzle handler in tests so that nothing leaves the machine.
 *
 * It follows the GraphQL API that Sonar runs in production (as of 2026-12-15):
 *  - a request that does not fit OPERATIONS fails the test, because Sonar would reject it
 *  - 64-bit integers are returned as strings, and only the fields asked for are returned
 *  - failed validation and missing permissions are HTTP 200 with an "errors" list
 *  - data usage that repeats a time, account, identifier and parent is silently discarded
 *
 * When Sonar's API changes, or the application starts using more of it, update OPERATIONS from the real API.
 */
final class FakeSonar
{
    private const NETFLOW_ON_PREMISE = [
        "id",
        "name",
        "ip",
        "last_processed_timestamp",
        "last_processed_filename",
        "last_processed_size",
        "statistics",
    ];

    /** For each operation: the fields it can return, and its input type and fields ("!" marks required ones). */
    private const OPERATIONS = [
        "account_ip_assignments" => [
            "returns" => ["account_id", "subnet"],
        ],
        "netflow_on_premises" => [
            "returns" => self::NETFLOW_ON_PREMISE,
        ],
        "createNetflowOnPremise" => [
            "returns" => self::NETFLOW_ON_PREMISE,
            "type" => "CreateNetflowOnPremiseMutationInput",
            "input" => ["name" => "string!", "ip" => "ip!"],
        ],
        "updateNetflowOnPremise" => [
            "returns" => self::NETFLOW_ON_PREMISE,
            "type" => "UpdateNetflowOnPremiseMutationInput",
            "input" => [
                "name" => "string",
                "ip" => "ip",
                "last_processed_timestamp" => "datetime",
                "last_processed_filename" => "string",
                "last_processed_size" => "int",
                "statistics" => "string",
                "unset_last_processed_timestamp" => "bool",
                "unset_last_processed_filename" => "bool",
                "unset_last_processed_size" => "bool",
            ],
        ],
        "deleteNetflowOnPremise" => [
            "returns" => ["success", "message"],
        ],
        "createDataUsages" => [
            "returns" => ["success", "message"],
            "type" => "[CreateDataUsageMutationInput]",
            "input" => [
                "time" => "datetime!",
                "inbytes" => "int!",
                "outbytes" => "int!",
                "account_id" => "int!",
                "ip_address" => "ip",
                "data_source_identifier" => "string!",
                "data_source_parent" => "string!",
            ],
        ],
    ];

    /** @var array<int, RequestInterface> Every HTTP request received, in order */
    public array $requests = [];

    /** @var array<int, array<string, mixed>> Registered collectors by ID */
    public array $netflowOnPremises = [];

    /** @var array<int, array{account_id: int, subnet: string}> */
    public array $ipAssignments = [];

    /** @var array<int, int> Accounts that exist without having an IP assignment */
    public array $accountIds = [];

    /** @var array<string, array<string, mixed>> Stored data usage, in the order it was accepted */
    public array $dataUsage = [];

    public bool $offline = false;

    /** @var array<int, string> Operations the API user has no permission for */
    public array $denied = [];

    // Deliberately far from the IDs a local database would assign by itself
    private int $nextId = 501;

    public function __construct(private readonly string $token)
    {
    }

    public function assignIp(int $accountId, string $subnet): void
    {
        $this->ipAssignments[] = ["account_id" => $accountId, "subnet" => $subnet];
    }

    /**
     * The input of each request for an operation, in the order they were received.
     *
     * @return array<int, array<int|string, mixed>>
     */
    public function received(string $operation): array
    {
        $inputs = [];
        foreach ($this->requests as $request) {
            $payload = json_decode((string)$request->getBody(), true);
            if ($this->parse($payload["query"])["operation"] === $operation) {
                $inputs[] = $payload["variables"]["input"] ?? [];
            }
        }

        return $inputs;
    }

    public function __invoke(RequestInterface $request): PromiseInterface
    {
        $this->requests[] = $request;

        if ($this->offline) {
            return Create::rejectionFor(new ConnectException("Connection refused", $request));
        }

        return Create::promiseFor($this->respond($request));
    }

    private function respond(RequestInterface $request): Response
    {
        if ($request->getMethod() !== "POST" || $request->getUri()->getPath() !== "/api/graphql") {
            return $this->json(["error" => "Not found."], 404);
        }
        if ($request->getHeaderLine("Authorization") !== "Bearer {$this->token}") {
            return $this->json(["error" => "Unauthenticated."], 401);
        }

        $payload = json_decode((string)$request->getBody(), true);
        $query = $this->parse($payload["query"]);
        $input = $payload["variables"]["input"] ?? [];
        $this->assertSonarAccepts($payload["query"], $query, $input);

        if (in_array($query["operation"], $this->denied, true)) {
            return $this->rejected($query["operation"], "Insufficient authorization to access resource.");
        }

        return match ($query["operation"]) {
            "account_ip_assignments" => $this->entities($query, $this->ipAssignments),
            "netflow_on_premises" => $this->entities($query, array_intersect_key(
                $this->netflowOnPremises,
                [$query["id"] => true]
            )),
            "createNetflowOnPremise" => $this->createNetflowOnPremise($query, $input),
            "updateNetflowOnPremise" => $this->updateNetflowOnPremise($query, $input),
            "deleteNetflowOnPremise" => $this->deleteNetflowOnPremise($query),
            "createDataUsages" => $this->createDataUsages($query, $input),
        };
    }

    private function createNetflowOnPremise(array $query, array $input): Response
    {
        if (in_array($input["ip"], array_column($this->netflowOnPremises, "ip"), true)) {
            return $this->invalid($query, ["ip" => ["The ip address has already been taken."]]);
        }

        $id = $this->nextId++;
        $this->netflowOnPremises[$id] = array_merge(
            array_fill_keys(self::NETFLOW_ON_PREMISE, null),
            ["id" => $id],
            $input
        );

        return $this->entity($query, $this->netflowOnPremises[$id]);
    }

    private function updateNetflowOnPremise(array $query, array $input): Response
    {
        if (! isset($this->netflowOnPremises[$query["id"]])) {
            return $this->invalid($query, ["id" => ["The selected id is invalid."]]);
        }

        $record = array_merge(
            $this->netflowOnPremises[$query["id"]],
            array_intersect_key($input, array_flip(self::NETFLOW_ON_PREMISE))
        );
        $progress = ["last_processed_timestamp", "last_processed_filename", "last_processed_size"];
        $cleared = array_filter($progress, fn (string $field) => $input["unset_{$field}"] ?? false);
        if ($cleared !== [] && count($cleared) !== count($progress)) {
            return $this->invalid($query, ["id" => ["All last process fields must be cleared at same time."]]);
        }
        $this->netflowOnPremises[$query["id"]] = array_merge($record, array_fill_keys($cleared, null));

        return $this->entity($query, $this->netflowOnPremises[$query["id"]]);
    }

    private function deleteNetflowOnPremise(array $query): Response
    {
        if (! isset($this->netflowOnPremises[$query["id"]])) {
            return $this->invalid($query, ["id" => ["The selected id is invalid."]]);
        }
        unset($this->netflowOnPremises[$query["id"]]);

        return $this->entity($query, ["success" => true, "message" => null]);
    }

    private function createDataUsages(array $query, array $input): Response
    {
        $accountIds = array_merge($this->accountIds, array_column($this->ipAssignments, "account_id"));
        $errors = [];
        foreach ($input as $position => $usage) {
            if (! in_array($usage["account_id"], $accountIds, true)) {
                $errors["{$position}.account_id"] = ["The selected {$position}.account_id is invalid."];
            }
        }
        if ($errors !== []) {
            return $this->invalid($query, $errors);
        }

        foreach ($input as $usage) {
            // Sonar keeps whole seconds only
            $usage["time"] = Carbon::parse($usage["time"])->toIso8601String();
            $key = implode("|", [
                $usage["time"],
                $usage["account_id"],
                $usage["data_source_identifier"],
                $usage["data_source_parent"],
            ]);
            $this->dataUsage[$key] ??= $usage;
        }

        return $this->entity($query, ["success" => true, "message" => null]);
    }

    /**
     * Pick the operation, its inline ID and the requested fields out of a query with a single operation.
     *
     * @return array{operation: string, id: ?int, fields: array<int, string>}
     */
    private function parse(string $query): array
    {
        Assert::assertSame(
            1,
            preg_match("/\{\s*(?<operation>\w+)\s*(?:\((?<arguments>[^)]*)\))?\s*\{/", $query, $match),
            "Sonar could not parse this query:\n{$query}"
        );
        preg_match("/\bid:\s*(\d+)/", $match["arguments"] ?? "", $id);
        // The innermost braces hold the fields of the returned object
        preg_match("/\{([^{}]+)\}/", $query, $selection);

        return [
            "operation" => $match["operation"],
            "id" => isset($id[1]) ? (int)$id[1] : null,
            "fields" => preg_split("/\s+/", trim($selection[1])),
        ];
    }

    private function assertSonarAccepts(string $queryText, array $query, array $input): void
    {
        $name = $query["operation"];
        Assert::assertArrayHasKey($name, self::OPERATIONS, "Sonar has no query or mutation called '{$name}'");
        $operation = self::OPERATIONS[$name];

        Assert::assertSame(
            [],
            array_values(array_diff($query["fields"], $operation["returns"])),
            "{$name} was asked for fields that Sonar does not have"
        );
        if (in_array($name, ["updateNetflowOnPremise", "deleteNetflowOnPremise"], true)) {
            Assert::assertNotNull($query["id"], "{$name} requires an id");
        }
        if (! isset($operation["input"])) {
            return;
        }

        Assert::assertStringContainsString("\$input: {$operation["type"]})", $queryText, "Wrong input type for {$name}");
        $rows = str_starts_with($operation["type"], "[") ? $input : [$input];
        foreach ($rows as $row) {
            $this->assertInputFits($name, $operation["input"], $row);
        }
    }

    /**
     * @param array<string, string> $definition
     * @param array<string, mixed> $row
     */
    private function assertInputFits(string $name, array $definition, array $row): void
    {
        Assert::assertSame(
            [],
            array_keys(array_diff_key($row, $definition)),
            "{$name} was sent fields that Sonar does not accept"
        );
        foreach ($definition as $field => $type) {
            $value = $row[$field] ?? null;
            if (is_null($value)) {
                Assert::assertStringEndsNotWith("!", $type, "{$name} requires '{$field}'");
                continue;
            }
            $fits = match (rtrim($type, "!")) {
                "string" => is_string($value),
                "int" => is_int($value) && $value >= 0,
                "bool" => is_bool($value),
                "ip" => filter_var($value, FILTER_VALIDATE_IP) !== false,
                "datetime" => is_string($value) && strtotime($value) !== false,
            };
            Assert::assertTrue($fits, "{$name} was sent an invalid {$type} in '{$field}': " . json_encode($value));
        }
    }

    private function entity(array $query, array $record): Response
    {
        return $this->json(["data" => [$query["operation"] => $this->select($query, $record)]]);
    }

    private function entities(array $query, array $records): Response
    {
        $entities = array_map(fn (array $record) => $this->select($query, $record), array_values($records));

        return $this->json(["data" => [$query["operation"] => ["entities" => $entities]]]);
    }

    private function select(array $query, array $record): array
    {
        $selected = array_intersect_key($record, array_flip($query["fields"]));
        foreach (array_intersect(["id", "account_id"], array_keys($selected)) as $field) {
            $selected[$field] = (string)$selected[$field];
        }

        return $selected;
    }

    private function invalid(array $query, array $messages): Response
    {
        return $this->rejected(
            $query["operation"],
            "Your input failed validation. Please check and try again.",
            ["validation" => $messages]
        );
    }

    private function rejected(string $operation, string $message, array $details = []): Response
    {
        $body = ["data" => [$operation => null], "errors" => [["message" => $message, ...$details]]];
        // This query can never be null in Sonar's schema, which makes the whole "data" key disappear instead
        if ($operation === "account_ip_assignments") {
            unset($body["data"]);
        }

        return $this->json($body);
    }

    private function json(array $body, int $status = 200): Response
    {
        return new Response($status, ["Content-Type" => "application/json"], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
