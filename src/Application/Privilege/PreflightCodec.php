<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

use SiteManager\Application\Provisioning\{CheckState,SiteParameters};

final class PreflightCodec
{
    public const string POLICY = 'debian13-managed-v1';
    public const int INPUT_LIMIT = 8192;
    public const int OUTPUT_LIMIT = 65536;

    public static function encodeRequest(PreflightRequest $request): string
    {
        $site = $request->site;
        return json_encode(['version' => 2,'operation' => 'site.preflight','parameters' => [
            'domain_ascii' => $site->domain,'driver' => $site->driver,'php_version' => $site->phpVersion,'document_root' => $site->documentRoot,
        ],'dry_run' => $request->dryRun], JSON_THROW_ON_ERROR);
    }

    public static function decodeRequest(string $json): PreflightRequest
    {
        $value = self::load($json, self::INPUT_LIMIT);
        self::fields($value, ['version','operation','parameters','dry_run']);
        if ($value->version !== 2 || $value->operation !== 'site.preflight' || !is_bool($value->dry_run)) {
            throw new \InvalidArgumentException('Invalid preflight request');
        }
        $params = $value->parameters;
        self::fields($params, ['domain_ascii','driver','php_version','document_root']);
        foreach (['domain_ascii','driver','document_root'] as $name) {
            if (!is_string($params->$name)) {
                throw new \InvalidArgumentException('Invalid parameter type');
            }
        }
        if ($params->php_version !== null && !is_string($params->php_version)) {
            throw new \InvalidArgumentException('Invalid PHP type');
        }
        $site = new SiteParameters($params->domain_ascii, $params->driver, $params->php_version, $params->document_root);
        if ($site->domain !== $params->domain_ascii || $site->driver !== $params->driver
            || $site->phpVersion !== $params->php_version || $site->documentRoot !== $params->document_root) {
            throw new \InvalidArgumentException('Noncanonical preflight parameters');
        }
        return new PreflightRequest($site, $value->dry_run);
    }

    public static function encodeResponse(PreflightResponse $response): string
    {
        return json_encode(['version' => 2,'status' => $response->status,'correlation_id' => $response->correlationId,
            'policy_version' => $response->policyVersion,'readiness' => $response->readiness,
            'checks' => array_map(static fn (PreflightCheck $check): array => ['id' => $check->id,'state' => $check->state->value,'reason_code' => $check->reasonCode,'evidence' => array_map(static fn (PreflightEvidence $item): array => ['source' => $item->source,'resource' => $item->resource,'result' => $item->result], $check->evidence)], $response->checks),
            'snapshot' => $response->snapshot], JSON_THROW_ON_ERROR);
    }

    public static function decodeResponse(string $json): PreflightResponse
    {
        $value = self::load($json, self::OUTPUT_LIMIT);
        self::fields($value, ['version','status','correlation_id','policy_version','readiness','checks','snapshot']);
        if ($value->version !== 2 || !is_string($value->status) || !is_string($value->correlation_id)
            || $value->policy_version !== self::POLICY || !in_array($value->readiness, ['ready','blocked'], true) || $value->snapshot !== null
            || !is_array($value->checks) || count($value->checks) > 128) {
            throw new \InvalidArgumentException('Invalid preflight response');
        }
        $checks = [];
        foreach ($value->checks as $check) {
            self::fields($check, ['id','state','reason_code','evidence']);
            if (!is_string($check->id) || !is_string($check->state) || !is_string($check->reason_code)
                || !is_array($check->evidence) || count($check->evidence) > 4 || ($state = CheckState::tryFrom($check->state)) === null) {
                throw new \InvalidArgumentException('Invalid preflight check');
            }
            $evidence = [];
            foreach ($check->evidence as $item) {
                self::fields($item, ['source','resource','result']);
                if (!is_string($item->source) || !is_string($item->resource) || !is_string($item->result)) {
                    throw new \InvalidArgumentException('Invalid evidence types');
                }
                $evidence[] = new PreflightEvidence($item->source, $item->resource, $item->result);
            }
            $checks[] = new PreflightCheck($check->id, $state, $check->reason_code, $evidence);
        }
        return new PreflightResponse($value->status, $value->correlation_id, $checks, $value->readiness);
    }

    /** @param list<string> $keys */
    public static function fields(mixed $value, array $keys): void
    {
        if (!$value instanceof \stdClass || count(get_object_vars($value)) !== count($keys)
            || array_diff(array_keys(get_object_vars($value)), $keys) !== []) {
            throw new \InvalidArgumentException('Invalid preflight fields');
        }
    }

    public static function load(string $json, int $limit): mixed
    {
        if (strlen($json) > $limit) {
            throw new \InvalidArgumentException('Preflight size limit');
        }
        try {
            $value = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
            // JSON уже проверен native parser. Отдельно выявляем повторные decoded object keys.
            preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\\[\\]:,]|[^\\s{}\\[\\]:,]+/s', $json, $matches);
            $stack = [];
            foreach ($matches[0] as $index => $token) {
                if ($token === '{' || $token === '[') {
                    $stack[] = [];
                } elseif ($token === '}' || $token === ']') {
                    array_pop($stack);
                } elseif (str_starts_with($token, '"') && ($matches[0][$index + 1] ?? null) === ':') {
                    $key = 'key:'.json_decode($token, true, 2, JSON_THROW_ON_ERROR);
                    $last = array_key_last($stack);
                    if ($last === null || isset($stack[$last][$key])) {
                        throw new \InvalidArgumentException('Duplicate JSON key');
                    }
                    $stack[$last][$key] = true;
                }
            }
            return $value;
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException('Invalid preflight JSON', 0, $exception);
        }
    }
}
