<?php

    namespace FederationLib\Classes;

    use FederationLib\Enums\IncidentType;
    use FederationLib\Enums\SuggestedActionType;
    use FederationLib\FederationClient;
    use FederationLib\Objects\ContentInput;
    use FederationLib\Objects\EntityQueryResult;
    use FederationLib\Objects\ScannedContent;
    use Throwable;

    class Upstreams
    {
        public const string HEADER = 'X-OFD-Upstream';
        /** @var array<string, FederationClient> The clients of the upstreams, keyed by their name */
        private static array $clients = [];

        /**
         * Checks if upstreams are consulted for the current request: upstreams are configured and the request was not
         * itself sent by a server consulting its upstreams
         *
         * @return bool True if upstreams are consulted
         */
        public static function isEnabled(): bool
        {
            return !isset($_SERVER['HTTP_X_OFD_UPSTREAM']) && count(Configuration::getUpstreamsConfiguration()->getServers()) > 0;
        }

        /**
         * Scans content on every upstream that scans content. The scanning rules of each result are computed by this
         * server, with its own modifiers and with respect to the given concerns, from what the upstream resolved
         *
         * @param ContentInput[] $contentInputs The content to scan, its text only (files are not forwarded)
         * @param string|null $author The identifier of the author, if any
         * @param IncidentType[]|null $concerns The effective concerns of the scan
         * @return array<string, ScannedContent> The result of each upstream that answered, keyed by its name
         */
        public static function scan(array $contentInputs, ?string $author, ?array $concerns): array
        {
            $results = self::run('scan', fn(FederationClient $client) => $client->scanContent($contentInputs, $author, concerns: $concerns));
            return array_map(fn(ScannedContent $result) => new ScannedContent(
                $result->getResolvedEntities(), $result->getAuthorEntity(), $result->getClassifications(),
                $result->getAdditionalScanResults(), $result->getDetections(), $concerns
            ), $results);
        }

        /**
         * Queries an entity on every upstream that is queried
         *
         * @param string $identifier The identifier of the entity, as it was queried
         * @param IncidentType[]|null $concerns The effective concerns of the query
         * @return array<string, EntityQueryResult> The result of each upstream that knows the entity, keyed by its name
         */
        public static function queryEntity(string $identifier, ?array $concerns): array
        {
            return self::run('query', fn(FederationClient $client) => $client->queryEntity($identifier, $concerns));
        }

        /**
         * Forwards a report to every upstream that reports are forwarded to. ILLEGAL_CONTENT reports and confidential
         * evidence are never forwarded, this server keeps them confidential
         *
         * @param string $entityIdentifier The identifier of the reported entity
         * @param ContentInput[] $contentInputs The evidence of the report
         * @param IncidentType $type The incident type of the report
         * @param string|null $message The message of the report
         * @return int The number of upstreams the report was forwarded to
         */
        public static function forwardReport(string $entityIdentifier, array $contentInputs, IncidentType $type, ?string $message): int
        {
            $contentInputs = array_values(array_filter($contentInputs, fn(ContentInput $input) => !$input->isConfidential()));
            if($type === IncidentType::ILLEGAL_CONTENT || count($contentInputs) === 0)
            {
                return 0;
            }

            return count(self::run('reports', fn(FederationClient $client) => $client->submitReport($entityIdentifier, $contentInputs, $type, $message)));
        }

        /**
         * Returns the stronger of two suggested actions: blocking the entity permanently, blocking it temporarily,
         * blocking the content, caution, then no action
         *
         * @param SuggestedActionType|null $a A suggested action
         * @param SuggestedActionType|null $b Another suggested action
         * @return SuggestedActionType|null The stronger suggested action
         */
        public static function strongerAction(?SuggestedActionType $a, ?SuggestedActionType $b): ?SuggestedActionType
        {
            return self::actionRank($b) > self::actionRank($a) ? $b : $a;
        }

        /**
         * Returns the rank of a suggested action, higher is stronger
         *
         * @param SuggestedActionType|null $action The suggested action
         * @return int The rank
         */
        private static function actionRank(?SuggestedActionType $action): int
        {
            return match($action)
            {
                null => 0,
                SuggestedActionType::CAUTION => 1,
                SuggestedActionType::BLOCK_CONTENT => 2,
                SuggestedActionType::TEMPORARILY_BLOCK_ENTITY => 3,
                SuggestedActionType::PERMANENTLY_BLOCK_ENTITY => 4,
            };
        }

        /**
         * Runs an operation on every upstream with the given capability at the same time
         *
         * @param string $capability The capability of the upstreams to contact: scan, query or reports
         * @param callable(FederationClient): mixed $operation The operation
         * @return array<string, mixed> The value of the operation for each upstream that succeeded, keyed by its name
         */
        private static function run(string $capability, callable $operation): array
        {
            $configuration = Configuration::getUpstreamsConfiguration();
            $tasks = [];
            foreach($configuration->getServers() as $name => $server)
            {
                if($server[$capability])
                {
                    $client = self::getClient($server);
                    $tasks[$name] = fn() => $operation($client);
                }
            }

            if(count($tasks) === 0)
            {
                return [];
            }

            $results = [];
            // The tasks may use any client, the upstreams are contacted at the same time
            $client = self::getClient($configuration->getServers()[array_key_first($tasks)]);
            foreach($client->parallel($tasks, $configuration->getConcurrency()) as $name => $result)
            {
                if($result instanceof Throwable)
                {
                    Logger::log()->warning(sprintf('Upstream %s failed (%s): %s', $name, $capability, $result->getMessage()));
                    continue;
                }

                $results[$name] = $result;
            }

            return $results;
        }

        /**
         * Returns the client of an upstream, created once per process
         *
         * @param array{name: string, endpoint: string, access_token: ?string} $server The upstream
         * @return FederationClient The client
         */
        private static function getClient(array $server): FederationClient
        {
            if(!isset(self::$clients[$server['name']]))
            {
                $configuration = Configuration::getUpstreamsConfiguration();
                $client = new FederationClient($server['endpoint'], $server['access_token']);
                $client->setTimeout($configuration->getTimeout());
                $client->setConnectTimeout($configuration->getConnectTimeout());
                $client->setHeader(self::HEADER, '1');
                self::$clients[$server['name']] = $client;
            }

            return self::$clients[$server['name']];
        }
    }
