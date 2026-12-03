<?php

    namespace FederationLib\Classes\Configuration;

    use FederationLib\Classes\Logger;

    class UpstreamsConfiguration
    {
        private int $timeout;
        private int $connectTimeout;
        private int $concurrency;
        /**
         * @var array<string, array{name: string, endpoint: string, access_token: ?string, scan: bool, query: bool, reports: bool, weight: float}>
         */
        private array $servers = [];

        /**
         * UpstreamsConfiguration constructor.
         *
         * @param array|null $configuration The upstreams configuration values
         */
        public function __construct(?array $configuration)
        {
            $configuration ??= [];
            $this->timeout = max(1, ConfigurationValues::parseDuration($configuration['timeout'] ?? 5, 5) ?? 5);
            $this->connectTimeout = max(1, min($this->timeout, ConfigurationValues::parseDuration($configuration['connect_timeout'] ?? 2, 2) ?? 2));
            $this->concurrency = max(1, (int)($configuration['concurrency'] ?? 8));

            // A list set by an environment variable (FEDERATION_UPSTREAMS_SERVERS) is JSON
            $servers = $configuration['servers'] ?? [];
            if(is_string($servers))
            {
                $servers = trim($servers) === '' ? [] : json_decode($servers, true);
            }

            if(!is_array($servers))
            {
                Logger::log()->warning('upstreams.servers must be a list of servers, no upstream is consulted');
                return;
            }

            foreach($servers as $index => $server)
            {
                $parsed = is_array($server) ? self::parseServer($server) : null;
                if($parsed === null)
                {
                    Logger::log()->warning(sprintf('upstreams.servers.%s is not a valid upstream server and is ignored', $index));
                    continue;
                }

                if(isset($this->servers[$parsed['name']]))
                {
                    Logger::log()->warning(sprintf('upstreams.servers.%s has the same name as another upstream (%s) and is ignored', $index, $parsed['name']));
                    continue;
                }

                $this->servers[$parsed['name']] = $parsed;
            }
        }

        /**
         * Parses an upstream server entry
         *
         * @param array $server The entry
         * @return array{name: string, endpoint: string, access_token: ?string, scan: bool, query: bool, reports: bool, weight: float}|null
         *         The server, null if the entry is not valid
         */
        private static function parseServer(array $server): ?array
        {
            $endpoint = $server['endpoint'] ?? null;
            $parts = is_string($endpoint) ? parse_url($endpoint) : false;
            if($parts === false || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true))
            {
                return null;
            }

            // The name is part of a scanning rule name (UPSTREAM_<NAME>), it defaults to the host of the endpoint
            $name = is_string($server['name'] ?? null) && $server['name'] !== '' ? $server['name'] : $parts['host'];
            $name = trim(preg_replace('/[^A-Z0-9]+/', '_', strtoupper($name)), '_');
            if($name === '')
            {
                return null;
            }

            $accessToken = $server['access_token'] ?? null;
            if($accessToken !== null && (!is_string($accessToken) || $accessToken === '' || preg_match('/\s/', $accessToken)))
            {
                return null;
            }

            $weight = $server['weight'] ?? 1.0;
            if(!is_numeric($weight) || !is_finite((float)$weight))
            {
                return null;
            }

            return [
                'name' => $name,
                'endpoint' => $endpoint,
                'access_token' => $accessToken,
                'scan' => ConfigurationValues::parseBool($server['scan'] ?? null, true),
                'query' => ConfigurationValues::parseBool($server['query'] ?? null, true),
                'reports' => $accessToken !== null && ConfigurationValues::parseBool($server['reports'] ?? null, false),
                'weight' => (float)$weight,
            ];
        }

        /**
         * Returns the maximum time a request to an upstream may take, in seconds
         *
         * @return int The timeout in seconds
         */
        public function getTimeout(): int
        {
            return $this->timeout;
        }

        /**
         * Returns the maximum time connecting to an upstream may take, in seconds, at most the timeout
         *
         * @return int The connect timeout in seconds
         */
        public function getConnectTimeout(): int
        {
            return $this->connectTimeout;
        }

        /**
         * Returns the maximum number of upstreams contacted at the same time
         *
         * @return int The concurrency
         */
        public function getConcurrency(): int
        {
            return $this->concurrency;
        }

        /**
         * Returns the valid upstream servers, keyed by their name
         *
         * @return array<string, array{name: string, endpoint: string, access_token: ?string, scan: bool, query: bool, reports: bool, weight: float}>
         */
        public function getServers(): array
        {
            return $this->servers;
        }
    }
