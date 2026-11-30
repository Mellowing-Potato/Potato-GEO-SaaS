<?php

namespace App\Models;

use App\Support\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * GEO-01：多引擎 AI 可见性监测连接（BYOK，按工作区隔离）。
 */
class AiVisibilityConnection extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'ai_visibility_connections';

    public const PROVIDERS = ['volces', 'dashscope', 'openai'];

    public const TEST_STATUS_PASSED = 'passed';

    public const TEST_STATUS_FAILED = 'failed';

    public const TEST_STATUS_UNKNOWN = 'unknown';

    protected $fillable = [
        'tenant_id',
        'provider',
        'label',
        'base_url',
        'model',
        'encrypted_key',
        'locale',
        'region',
        'protocol_version',
        'is_active',
        'revision',
        'last_tested_at',
        'last_test_status',
    ];

    protected $hidden = ['encrypted_key'];

    protected function casts(): array
    {
        return [
            'encrypted_key' => 'encrypted',
            'is_active' => 'boolean',
            'revision' => 'integer',
            'last_tested_at' => 'datetime',
        ];
    }

    public function getDecryptedKey(): string
    {
        return (string) $this->encrypted_key;
    }

    public function maskedKey(): string
    {
        return self::maskSecret($this->getDecryptedKey());
    }

    public static function maskSecret(string $secret): string
    {
        $trimmed = trim($secret);
        if (strlen($trimmed) <= 8) {
            return '••••';
        }
        if (str_starts_with(strtolower($trimmed), 'sk-')) {
            return substr($trimmed, 0, 3).'...'.substr($trimmed, -4);
        }

        return substr($trimmed, 0, 3).'...'.substr($trimmed, -4);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
