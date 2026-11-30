<?php

namespace App\Services\Geo\AiVisibility;

use App\Models\AiVisibilityConnection;
use App\Models\AiVisibilityRun;
use App\Models\ModelCallLog;
use App\Models\Tenant;
use App\Models\TenantAiKey;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\OutboundRequestFailedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Support\OperationalTextRedactor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * GEO-01：多引擎 AI 可见性监测连接管理、分供应商主机安全校验、探针测试与每日预算门控服务。
 */
final class AiVisibilityConnectionService
{
    public function __construct(
        private readonly SafeOutboundHttpClient $outbound,
        private readonly AiVisibilityConfigurationResolver $config,
        private readonly VisibilityAdapterRegistry $adapters,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listForTenant(int $tenantId): array
    {
        $items = [];

        $legacyKey = TenantAiKey::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('slot', 'visibility')
            ->where('provider', 'volces')
            ->first();

        if ($legacyKey !== null) {
            $items[] = $this->formatLegacyKey($legacyKey);
        }

        if (Schema::hasTable('ai_visibility_connections')) {
            $connections = AiVisibilityConnection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->orderBy('id')
                ->get();

            foreach ($connections as $connection) {
                $items[] = $this->formatConnection($connection);
            }
        }

        return [
            'data' => $items,
            'providers' => $this->adapters->catalog(),
            'budget' => $this->dailyBudgetSummary($tenantId),
        ];
    }

    /**
     * 新增监测连接：严格校验供应商、HTTPS 协议、分供应商官方主机白名单与 Outbound SSRF，绝不自动发起付费调用。
     *
     * @param  array<string, mixed>  $input
     */
    public function create(int $tenantId, array $input): AiVisibilityConnection
    {
        $validated = Validator::make($input, [
            'provider' => ['required', 'string', Rule::in(AiVisibilityConnection::PROVIDERS)],
            'label' => ['nullable', 'string', 'max:120'],
            'base_url' => ['required', 'string', 'max:2048'],
            'model' => ['required', 'string', 'max:120', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9._:\/\-]*$/'],
            'api_key' => ['required', 'string', 'min:1', 'max:500', 'regex:/^[^\s\x00-\x1f\x7f]+$/'],
            'locale' => ['nullable', 'string', 'max:20'],
            'region' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();

        $provider = strtolower(trim((string) $validated['provider']));
        $baseUrl = $this->validateSafeBaseUrl($provider, (string) $validated['base_url']);
        $model = trim((string) $validated['model']);
        $locale = $this->normalizeLocale($validated['locale'] ?? null);
        $region = $this->cleanNullableString($validated['region'] ?? null, 64);
        $label = $this->cleanNullableString($validated['label'] ?? null, 120)
            ?? ($this->config->providerLabel($provider).' · '.$model);
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        return AiVisibilityConnection::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'provider' => $provider,
            'label' => $label,
            'base_url' => $baseUrl,
            'model' => $model,
            'encrypted_key' => (string) $validated['api_key'],
            'locale' => $locale,
            'region' => $region,
            'protocol_version' => $this->config->defaultProtocolVersion($provider),
            'is_active' => $isActive,
            'revision' => 1,
            'last_tested_at' => null,
            'last_test_status' => null,
        ]);
    }

    /**
     * 更新监测连接：任何凭据、地址、模型、供应商、语言或启停变更均递增 revision；
     * 修改供应商或 base_url 时强制要求重新填写 API Key，严禁将旧供应商/旧主机凭据发往新目标。
     *
     * @param  array<string, mixed>  $input
     */
    public function update(int $tenantId, int $connectionId, array $input): AiVisibilityConnection
    {
        $validated = Validator::make($input, [
            'provider' => ['sometimes', 'required', 'string', Rule::in(AiVisibilityConnection::PROVIDERS)],
            'label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'base_url' => ['sometimes', 'required', 'string', 'max:2048'],
            'model' => ['sometimes', 'required', 'string', 'max:120', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9._:\/\-]*$/'],
            'api_key' => ['nullable', 'string', 'min:1', 'max:500', 'regex:/^[^\s\x00-\x1f\x7f]+$/'],
            'locale' => ['sometimes', 'nullable', 'string', 'max:20'],
            'region' => ['sometimes', 'nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($tenantId, $connectionId, $validated): AiVisibilityConnection {
            $connection = AiVisibilityConnection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($connectionId)
                ->lockForUpdate()
                ->firstOrFail();

            $nextProvider = array_key_exists('provider', $validated)
                ? strtolower(trim((string) $validated['provider']))
                : (string) $connection->provider;

            $rawBaseUrl = array_key_exists('base_url', $validated)
                ? (string) $validated['base_url']
                : (string) $connection->base_url;
            $nextBaseUrl = $this->validateSafeBaseUrl($nextProvider, $rawBaseUrl);

            $nextModel = array_key_exists('model', $validated)
                ? trim((string) $validated['model'])
                : (string) $connection->model;

            $nextLocale = array_key_exists('locale', $validated)
                ? $this->normalizeLocale($validated['locale'])
                : (string) ($connection->locale ?: 'zh-CN');

            $nextRegion = array_key_exists('region', $validated)
                ? $this->cleanNullableString($validated['region'], 64)
                : $connection->region;

            $nextIsActive = array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : (bool) $connection->is_active;

            $nextLabel = array_key_exists('label', $validated)
                ? ($this->cleanNullableString($validated['label'], 120) ?? ($this->config->providerLabel($nextProvider).' · '.$nextModel))
                : (string) $connection->label;

            $endpointOrProviderChanged = $nextProvider !== (string) $connection->provider
                || $nextBaseUrl !== rtrim((string) $connection->base_url, '/');

            $suppliedKey = isset($validated['api_key']) ? (string) $validated['api_key'] : '';
            if ($suppliedKey === '') {
                if ($endpointOrProviderChanged) {
                    throw ValidationException::withMessages([
                        'api_key' => '修改供应商或接入地址时，必须重新填写对应服务的 API Key，禁止沿用旧凭据。',
                    ]);
                }
                $nextApiKey = $connection->getDecryptedKey();
            } else {
                $nextApiKey = $suppliedKey;
            }

            $currentKey = $connection->getDecryptedKey();
            $keyChanged = ! hash_equals($currentKey, $nextApiKey);
            $identityChanged = $keyChanged
                || $endpointOrProviderChanged
                || $nextModel !== (string) $connection->model
                || $nextLocale !== (string) ($connection->locale ?: 'zh-CN')
                || $nextRegion !== $connection->region
                || $nextIsActive !== (bool) $connection->is_active;

            $targetChanged = $keyChanged
                || $endpointOrProviderChanged
                || $nextModel !== (string) $connection->model;

            $updates = [
                'provider' => $nextProvider,
                'label' => $nextLabel,
                'base_url' => $nextBaseUrl,
                'model' => $nextModel,
                'locale' => $nextLocale,
                'region' => $nextRegion,
                'protocol_version' => $this->config->defaultProtocolVersion($nextProvider),
                'is_active' => $nextIsActive,
            ];
            if ($keyChanged) {
                $updates['encrypted_key'] = $nextApiKey;
            }
            if ($identityChanged) {
                $updates['revision'] = (int) $connection->revision + 1;
            }
            if ($targetChanged) {
                $updates['last_tested_at'] = null;
                $updates['last_test_status'] = null;
            }

            $connection->update($updates);

            return $connection->fresh();
        });
    }

    /**
     * 删除监测连接：已有历史 ai_visibility_runs 保留快照与引擎标签不受破坏。
     */
    public function delete(int $tenantId, int $connectionId): AiVisibilityConnection
    {
        $connection = AiVisibilityConnection::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereKey($connectionId)
            ->firstOrFail();

        $connection->delete();

        return $connection;
    }

    /**
     * 显式连接测试：走对应 Adapter 的真实联网搜索探针并记录 ModelCallLog，未知状态绝不自动重试。
     *
     * @return array<string, mixed>
     */
    public function test(int $tenantId, int $userId, string $rawConnectionId): array
    {
        $connectionModel = null;
        if ($rawConnectionId === AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID) {
            $target = $this->config->targetFromActiveLegacy($tenantId);
            if ($target === null) {
                abort(404);
            }
        } else {
            if (preg_match('/^\d+$/', $rawConnectionId) !== 1) {
                abort(404);
            }
            $connectionModel = AiVisibilityConnection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey((int) $rawConnectionId)
                ->firstOrFail();
            $target = $this->config->targetFromConnection($connectionModel);
        }

        $adapter = $this->adapters->get($target->provider);
        $result = $adapter->probe($target);

        if ($result->pendingReconciliation) {
            $this->recordProbeCallLog($tenantId, $userId, $target, $result, 'unknown');
            if ($connectionModel !== null) {
                $connectionModel->update([
                    'last_tested_at' => now(),
                    'last_test_status' => AiVisibilityConnection::TEST_STATUS_UNKNOWN,
                ]);
            }

            return [
                'ok' => false,
                'success' => false,
                'pending_reconciliation' => true,
                'status' => AiVisibilityConnection::TEST_STATUS_UNKNOWN,
                'search_performed' => false,
                'provider' => $target->provider,
                'model' => $target->model,
                'protocol_version' => $result->protocolVersion,
                'message' => '联网探针结果未知，为防止重复计费未自动重试；请核对供应商账单或稍后手动复测。',
                'connection' => $connectionModel !== null ? $this->formatConnection($connectionModel->fresh()) : null,
            ];
        }

        if (! $result->success) {
            $this->recordProbeCallLog($tenantId, $userId, $target, $result, 'failed');
            if ($connectionModel !== null) {
                $connectionModel->update([
                    'last_tested_at' => now(),
                    'last_test_status' => AiVisibilityConnection::TEST_STATUS_FAILED,
                ]);
            }

            return [
                'ok' => false,
                'success' => false,
                'pending_reconciliation' => false,
                'status' => AiVisibilityConnection::TEST_STATUS_FAILED,
                'search_performed' => $result->isSearchPerformed(),
                'provider' => $target->provider,
                'model' => $target->model,
                'protocol_version' => $result->protocolVersion,
                'message' => OperationalTextRedactor::redact($result->errorMessage) ?: '联网搜索连接测试未通过。',
                'connection' => $connectionModel !== null ? $this->formatConnection($connectionModel->fresh()) : null,
            ];
        }

        if (! $result->isSearchPerformed()) {
            $this->recordProbeCallLog($tenantId, $userId, $target, $result, 'failed');
            if ($connectionModel !== null) {
                $connectionModel->update([
                    'last_tested_at' => now(),
                    'last_test_status' => AiVisibilityConnection::TEST_STATUS_FAILED,
                ]);
            }

            return [
                'ok' => false,
                'success' => false,
                'pending_reconciliation' => false,
                'status' => AiVisibilityConnection::TEST_STATUS_FAILED,
                'search_performed' => false,
                'provider' => $target->provider,
                'model' => $target->model,
                'protocol_version' => $result->protocolVersion,
                'message' => '接口可达，但本次探针未触发实际联网搜索（web_search_call=0），请确认该模型支持官方 Responses 联网搜索工具。',
                'connection' => $connectionModel !== null ? $this->formatConnection($connectionModel->fresh()) : null,
            ];
        }

        $this->recordProbeCallLog($tenantId, $userId, $target, $result, 'completed');
        if ($connectionModel !== null) {
            $connectionModel->update([
                'last_tested_at' => now(),
                'last_test_status' => AiVisibilityConnection::TEST_STATUS_PASSED,
            ]);
        }

        return [
            'ok' => true,
            'success' => true,
            'pending_reconciliation' => false,
            'status' => AiVisibilityConnection::TEST_STATUS_PASSED,
            'search_performed' => true,
            'search_call_count' => $result->searchCallCount,
            'provider' => $target->provider,
            'model' => $target->model,
            'protocol_version' => $result->protocolVersion,
            'message' => '官方联网搜索连接测试通过。',
            'connection' => $connectionModel !== null ? $this->formatConnection($connectionModel->fresh()) : null,
        ];
    }

    /**
     * 解析入队所需的活跃连接快照计划列表（不暴露明文 Key）。
     *
     * @param  array<int, mixed>|null  $rawConnectionIds
     * @return list<array{
     *   visibility_connection_id: ?int,
     *   engine_key: string,
     *   engine_label: string,
     *   provider: string,
     *   model: string,
     *   locale: string,
     *   protocol_version: string,
     *   snapshot: array<string, mixed>,
     *   config_version: string
     * }>
     */
    public function resolveDispatchPlans(int $tenantId, ?array $rawConnectionIds, ?string $cohortLocale = null): array
    {
        $maxEngines = $this->config->maxEnginesPerBatch();

        if ($rawConnectionIds !== null) {
            $normalizedIds = [];
            $seen = [];
            foreach ($rawConnectionIds as $rawId) {
                $token = $this->normalizeSelectionToken($rawId);
                if ($token === null) {
                    throw ValidationException::withMessages([
                        'connection_ids' => '所选监测连接标识格式无效。',
                    ]);
                }
                if (isset($seen[$token])) {
                    continue;
                }
                $seen[$token] = true;
                $normalizedIds[] = $token;
            }

            if ($normalizedIds === [] || count($normalizedIds) > $maxEngines) {
                throw ValidationException::withMessages([
                    'connection_ids' => '单次监测需选择 1 至 '.$maxEngines.' 个活跃监测引擎连接。',
                ]);
            }

            $plans = [];
            foreach ($normalizedIds as $selectionId) {
                if ($selectionId === AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID) {
                    $legacyPlan = $this->buildLegacyDispatchPlan($tenantId, $cohortLocale);
                    if ($legacyPlan === null) {
                        throw ValidationException::withMessages([
                            'connection_ids' => '默认豆包监测槽位未启用或未配置，请重新选择可用监测连接。',
                        ]);
                    }
                    $plans[] = $legacyPlan;

                    continue;
                }

                $connId = (int) $selectionId;
                $conn = Schema::hasTable('ai_visibility_connections')
                    ? AiVisibilityConnection::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->whereKey($connId)
                        ->first()
                    : null;

                if ($conn === null || ! $conn->is_active) {
                    throw ValidationException::withMessages([
                        'connection_ids' => '所选监测连接不存在、不属于当前工作区或尚未启用。',
                    ]);
                }

                $plans[] = $this->buildConnectionDispatchPlan($conn, $cohortLocale);
            }

            return $plans;
        }

        // 未传 connection_ids 时无缝回退兼容默认连接（优先既有 slot=visibility，其次首个活跃多引擎连接）。
        $legacyPlan = $this->buildLegacyDispatchPlan($tenantId, $cohortLocale);
        if ($legacyPlan !== null) {
            return [$legacyPlan];
        }

        if (Schema::hasTable('ai_visibility_connections')) {
            $firstActive = AiVisibilityConnection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();
            if ($firstActive !== null) {
                return [$this->buildConnectionDispatchPlan($firstActive, $cohortLocale)];
            }
        }

        throw ValidationException::withMessages([
            'configuration' => '未配置豆包监测，请先在设置中填写模型配置。',
        ]);
    }

    /**
     * 按租户统计当日全部已入队/完成/失败/未知运行与剩余调用硬上限。
     *
     * @return array<string, int>
     */
    public function dailyBudgetSummary(int $tenantId): array
    {
        $dailyMax = $this->config->dailyMaxCalls();
        $now = CarbonImmutable::now();
        $startOfDay = $now->startOfDay();
        $endOfDay = $now->endOfDay();

        $baseQuery = AiVisibilityRun::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$startOfDay, $endOfDay]);

        $usedToday = (int) (clone $baseQuery)->count();
        $unknownToday = (int) (clone $baseQuery)
            ->where('status', AiVisibilityRun::STATUS_RECONCILIATION_REQUIRED)
            ->count();

        return [
            'daily_max_calls' => $dailyMax,
            'used_today' => $usedToday,
            'remaining_today' => max(0, $dailyMax - $usedToday),
            'unknown_today' => $unknownToday,
            'max_engines_per_batch' => $this->config->maxEnginesPerBatch(),
            'max_questions' => $this->config->maxQuestions(),
            'max_cohort_questions' => $this->config->maxCohortQuestions(),
            'max_sample_count' => $this->config->maxSampleCount(),
        ];
    }

    /**
     * 在数据库事务内锁定租户行并校验当日硬上限（含待核对未知尝试），超限时 422 拦截且 0 入队。
     */
    public function assertDailyBudgetWithinLimitLocked(int $tenantId, int $plannedCalls): void
    {
        Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
        $budget = $this->dailyBudgetSummary($tenantId);

        if ($budget['used_today'] + $plannedCalls > $budget['daily_max_calls']) {
            throw ValidationException::withMessages([
                'budget' => '当前工作区今日监测调用次数已达上限（今日硬上限 '.$budget['daily_max_calls']
                    .' 次，已使用 '.$budget['used_today'].' 次［含待核对未知尝试 '.$budget['unknown_today']
                    .' 次］，剩余 '.$budget['remaining_today'].' 次；本次计划 '.$plannedCalls.' 次），未创建任何任务。',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function formatConnection(AiVisibilityConnection $connection): array
    {
        $snapshot = $this->config->snapshotForConnection($connection);
        $locale = trim((string) $connection->locale) !== '' ? trim((string) $connection->locale) : 'zh-CN';

        return [
            'id' => (int) $connection->id,
            'selection_id' => (string) $connection->id,
            'source' => 'visibility_connection',
            'provider' => (string) $connection->provider,
            'provider_name' => $this->config->providerLabel((string) $connection->provider),
            'label' => (string) $connection->label,
            'base_url' => (string) $connection->base_url,
            'model' => (string) $connection->model,
            'key_preview' => $connection->maskedKey(),
            'masked_key' => $connection->maskedKey(),
            'locale' => $locale,
            'region' => $connection->region,
            'protocol_version' => (string) ($connection->protocol_version ?: $this->config->defaultProtocolVersion((string) $connection->provider)),
            'is_active' => (bool) $connection->is_active,
            'revision' => (int) $connection->revision,
            'read_only' => false,
            'config_version' => $this->config->configVersion($snapshot, $locale),
            'last_tested_at' => optional($connection->last_tested_at)?->toIso8601String(),
            'last_test_status' => $connection->last_test_status,
            'created_at' => optional($connection->created_at)?->toIso8601String(),
            'updated_at' => optional($connection->updated_at)?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLegacyKey(TenantAiKey $key): array
    {
        $baseUrl = rtrim((string) ($key->metadata['base_url'] ?? ''), '/');
        $model = (string) ($key->metadata['model'] ?? '');
        $configVersion = null;
        if ($key->is_active) {
            $snapshot = $this->config->snapshot();
            if (! isset($snapshot['error'])) {
                $configVersion = $this->config->configVersion($snapshot, 'zh-CN');
            }
        }

        return [
            'id' => AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID,
            'selection_id' => AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID,
            'source' => 'legacy_slot',
            'legacy_key_id' => (int) $key->id,
            'provider' => 'volces',
            'provider_name' => $this->config->providerLabel('volces'),
            'label' => trim((string) $key->label) !== '' ? trim((string) $key->label) : '火山方舟（豆包 · 默认兼容槽）',
            'base_url' => $baseUrl,
            'model' => $model,
            'key_preview' => AiVisibilityConnection::maskSecret($key->getDecryptedKey()),
            'masked_key' => AiVisibilityConnection::maskSecret($key->getDecryptedKey()),
            'locale' => 'zh-CN',
            'region' => null,
            'protocol_version' => $this->config->defaultProtocolVersion('volces'),
            'is_active' => (bool) $key->is_active,
            'revision' => 1,
            'read_only' => true,
            'config_version' => $configVersion,
            'last_tested_at' => null,
            'last_test_status' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildLegacyDispatchPlan(int $tenantId, ?string $cohortLocale): ?array
    {
        $target = $this->config->targetFromActiveLegacy($tenantId);
        if ($target === null) {
            return null;
        }
        $snapshot = $this->config->snapshot();
        if (isset($snapshot['error'])) {
            return null;
        }
        $locale = trim((string) ($cohortLocale ?? '')) !== '' ? trim((string) $cohortLocale) : 'zh-CN';

        return [
            'visibility_connection_id' => null,
            'engine_key' => AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID,
            'engine_label' => $target->label,
            'provider' => $target->provider,
            'model' => $target->model,
            'locale' => $locale,
            'protocol_version' => $target->protocolVersion,
            'snapshot' => $snapshot,
            'config_version' => $this->config->configVersion($snapshot, $locale),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildConnectionDispatchPlan(AiVisibilityConnection $connection, ?string $cohortLocale): array
    {
        $snapshot = $this->config->snapshotForConnection($connection);
        $connLocale = trim((string) $connection->locale) !== '' ? trim((string) $connection->locale) : 'zh-CN';
        $effectiveLocale = trim((string) ($cohortLocale ?? '')) !== '' ? trim((string) $cohortLocale) : $connLocale;
        $provider = (string) $connection->provider;
        $protocolVersion = trim((string) $connection->protocol_version) !== ''
            ? trim((string) $connection->protocol_version)
            : $this->config->defaultProtocolVersion($provider);
        $label = trim((string) $connection->label) !== ''
            ? trim((string) $connection->label)
            : ($this->config->providerLabel($provider).' · '.$connection->model);

        return [
            'visibility_connection_id' => (int) $connection->id,
            'engine_key' => 'conn:'.$connection->id,
            'engine_label' => $label,
            'provider' => $provider,
            'model' => (string) $connection->model,
            'locale' => $effectiveLocale,
            'protocol_version' => $protocolVersion,
            'snapshot' => $snapshot,
            'config_version' => $this->config->configVersion($snapshot, $effectiveLocale),
        ];
    }

    private function validateSafeBaseUrl(string $provider, string $rawBaseUrl): string
    {
        $baseUrl = rtrim(trim($rawBaseUrl), '/');
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages([
                'base_url' => '监测接入地址不能包含账号、密码、查询参数或片段。',
            ]);
        }

        try {
            $this->config->policyForProvider($provider)->assertAllowed($baseUrl.'/responses');
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'base_url' => '监测地址必须使用 HTTPS，且严格匹配所选供应商（'.$this->config->providerLabel($provider).'）的官方主机白名单。',
            ]);
        }

        try {
            $this->outbound->withEnforcement()->resolveTarget($baseUrl.'/responses');
        } catch (OutboundRequestBlockedException|OutboundRequestFailedException) {
            throw ValidationException::withMessages([
                'base_url' => '监测地址未通过安全出站检查（拒绝私网、回环及不可达主机）。',
            ]);
        }

        return $baseUrl;
    }

    private function recordProbeCallLog(
        int $tenantId,
        int $userId,
        VisibilityConnectionTarget $target,
        AiVisibilityResult $result,
        string $status,
    ): void {
        $usageAvailable = ($result->gateway['usage_available'] ?? ($result->usage['usage_available'] ?? false)) === true;
        $promptTokens = $usageAvailable ? $result->promptTokens : null;
        $completionTokens = $usageAvailable ? $result->completionTokens : null;
        $totalTokens = $usageAvailable ? ($result->promptTokens + $result->completionTokens) : null;

        ModelCallLog::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'project_id' => null,
            'provider' => $target->provider,
            'model' => $target->model,
            'status' => $status,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'duration_seconds' => $result->durationSeconds,
            'metadata' => [
                'feature' => 'visibility-connection-test',
                'visibility_connection_id' => $target->visibilityConnectionId,
                'engine_key' => $target->connectionKey,
                'protocol_version' => $result->protocolVersion,
                'provider_request_id' => $result->providerRequestId ?? ($result->gateway['provider_request_id'] ?? null),
                'search_performed' => $result->isSearchPerformed(),
                'search_call_count' => $result->searchCallCount,
                'usage_available' => $usageAvailable,
                'failure_category' => $result->failureCategory,
            ],
        ]);
    }

    private function normalizeSelectionToken(mixed $raw): ?string
    {
        if (is_int($raw)) {
            return $raw > 0 ? (string) $raw : null;
        }
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID || $trimmed === 'legacy') {
            return AiVisibilityConfigurationResolver::LEGACY_SELECTION_ID;
        }
        if (str_starts_with($trimmed, 'conn:')) {
            $trimmed = substr($trimmed, 5);
        }
        if (preg_match('/^[1-9]\d*$/', $trimmed) === 1) {
            return $trimmed;
        }

        return null;
    }

    private function normalizeLocale(mixed $raw): string
    {
        $locale = trim((string) ($raw ?? ''));
        if ($locale === '') {
            return 'zh-CN';
        }
        if (preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,2}$/', $locale) !== 1) {
            throw ValidationException::withMessages([
                'locale' => '语言/地区标识格式无效（示例：zh-CN、en-US）。',
            ]);
        }

        return $locale;
    }

    private function cleanNullableString(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }
}
