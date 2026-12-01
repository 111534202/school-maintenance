<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 *
 * @property int $id
 * @property int|null $maintenance_plan_id
 * @property int|null $device_id
 * @property string $source
 * @property string $status
 * @property int|null $assigned_to
 * @property \Illuminate\Support\Carbon|null $scheduled_date
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int|null $device_category_id
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable([
    'maintenance_plan_id',
    'device_id',
    'device_category_id',
    'source',
    'status',
    'assigned_to',
    'scheduled_date',
    'started_at',
])]
class MaintenanceOrder extends Model
{
    /** @use HasFactory<\Database\Factories\MaintenanceOrderFactory> */
    use HasFactory;
    use SoftDeletes;   // 取消／刪除＝軟刪除（deleted_at 有時間就是已取消，列表與統計不再列出，資料仍保留）

    // 工單來源：定期排程 / AI 辨識（本週僅會用到 SOURCE_PERIODIC，SOURCE_AI 由後續 AI 任務接手）
    public const SOURCE_PERIODIC = 'periodic';

    public const SOURCE_AI = 'ai';

    // 基本狀態：待處理 / 進行中 / 已完成（完整狀態流程與保養結果的串接由第2週任務接手）
    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    // 已中止：設備淘汰時，還沒做完的工單自動中止（終點，和已完成一樣唯讀，不再列入完成率分母）。
    public const STATUS_ABORTED = 'aborted';

    // 第三正規化：已經指定了一台設備（device_id），類別由設備推得，不另存 device_category_id（儲存時自動清掉）。
    protected static function booted(): void
    {
        static::saving(function (self $model) {
            if ($model->device_id !== null) {
                $model->device_category_id = null;
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scheduled_date' => 'date',
            'started_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MaintenancePlan, $this> */
    public function maintenancePlan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class);
    }

    /**
     * 對應設備（唯讀引用林政寬的 Device Model，含已軟刪除的設備，避免歷史工單查不到設備）。
     *
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    /**
     * 設備類別：device_category_id 指向 device_categories（保養項目／計畫／工單要針對哪一類設備）。
     *
     * @return BelongsTo<DeviceCategory, $this>
     */
    public function deviceCategory(): BelongsTo
    {
        return $this->belongsTo(DeviceCategory::class);
    }

    /**
     * 畫面顯示用的設備類別名稱：有設備就用設備本身的類別，沒有設備（只針對一類設備的工單）才用工單自己的設備類別。
     */
    public function categoryName(): ?string
    {
        return $this->device?->category?->name ?? $this->deviceCategory?->name;
    }

    /** @return HasOne<MaintenanceResult, $this> */
    public function result(): HasOne
    {
        return $this->hasOne(MaintenanceResult::class);
    }

    /**
     * 負責人（由保養管理者指派，沒指派是空白）。
     *
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();   // 帳號刪除後，舊紀錄仍看得到是誰
    }

    /**
     * 這位用戶能不能看全部保養工單：保養管理者，或本來就不做保養回報、只需要查看的人（例如主管）。
     * 只有回報權限的人（維修人員）只看得到指派給自己的。
     */
    public static function seesAll(User $user): bool
    {
        return $user->can('maintenance.manage') || ! $user->can('maintenance.report');
    }

    /**
     * 只撈這位用戶看得到的工單；清單、匯出、設備履歷都用它。
     *
     * @param  Builder<MaintenanceOrder>  $query
     * @return Builder<MaintenanceOrder>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return self::seesAll($user) ? $query : $query->where('maintenance_orders.assigned_to', $user->id);
    }

    /** 這位用戶能不能打開這一張工單（詳細頁、結果頁、結果的照片）。 */
    public function isVisibleTo(User $user): bool
    {
        return self::seesAll($user) || $this->assigned_to === $user->id;
    }

    /** 還沒做完（待處理、進行中）的工單。 */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_IN_PROGRESS]);
    }

    /** 已定案、不能再變動的工單：已完成，或因設備淘汰而中止。 */
    public function isFinal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_ABORTED], true);
    }

    /** 逾期：還沒做完，而且排定保養日期早於今天。 */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->unfinished()->whereNotNull('scheduled_date')->whereDate('scheduled_date', '<', now()->toDateString());
    }

    /** 一週內到期（含已逾期）：還沒做完，而且排定保養日期在今天起算 $days 天以內。 */
    public function scopeDueWithin(Builder $query, int $days = 7): Builder
    {
        return $query->unfinished()->whereNotNull('scheduled_date')->whereDate('scheduled_date', '<=', now()->addDays($days)->toDateString());
    }

    /** 這張工單是不是已經逾期。 */
    public function isOverdue(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_IN_PROGRESS], true)
            && $this->scheduled_date !== null
            && $this->scheduled_date->toDateString() < now()->toDateString();
    }

    /** 這張工單現在能不能按「開始保養」：還在待處理、還沒有回報結果，而且這位用戶是能回報的人。 */
    public function canBeStartedBy(User $user): bool
    {
        return $this->status === self::STATUS_PENDING && $this->result === null && $this->canBeReportedBy($user);
    }

    /** 這位用戶能不能回報這張工單的結果：只有負責人與保養管理者（沒指派的工單要先指派，維修人員看不到也不能回報）。 */
    public function canBeReportedBy(User $user): bool
    {
        if (! $user->can('maintenance.report')) {
            return false;
        }

        // 已完成、已中止的工單是定案，不能再回報結果。
        if ($this->isFinal()) {
            return false;
        }

        return $this->assigned_to === $user->id || $user->can('maintenance.manage');
    }

    /**
     * 給設備履歷、Dashboard 等其他模組使用的穩定查詢介面（第 2 週任務 6）：
     * 只回傳已完成的保養工單，不用讓其他模組自己拼 where 條件。
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    /**
     * 工單編號（畫面上看得到、講得出口的編號）：定期保養是 MO-00012，AI 預防保養是 AI-00012。
     * 前綴由來源決定，所以一眼就能分辨這張工單是人建立的還是 AI 提出的；數字就是資料表的編號。
     */
    public function displayNumber(): string
    {
        return ($this->source === self::SOURCE_AI ? 'AI-' : 'MO-') . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * 畫面顯示用的中文標籤，統一放在 Model 上避免每個 view 各寫一份。
     */
    public function sourceLabel(): string
    {
        return $this->source === self::SOURCE_AI ? 'AI 辨識' : '定期';
    }

    /**
     * 來源標籤的 Bootstrap badge 顏色：AI 辨識用醒目的 info 色，定期用灰色（第 4 週任務 5）。
     */
    public function sourceColor(): string
    {
        return $this->source === self::SOURCE_AI ? 'info' : 'secondary';
    }

    /**
     * @return array{0: string, 1: string} [中文標籤, Bootstrap badge 顏色]
     */
    public function statusLabel(): array
    {
        // 保養結果是 NG 的工單不顯示「已完成」，直接顯示去向：已轉成報修單（或還沒轉成）；後續維修由報修單追蹤。
        if ($this->status === self::STATUS_COMPLETED && ($result = $this->result) && $result->isNg()) {
            return $result->ng_conversion_status === MaintenanceResult::NG_CONVERSION_CONVERTED
                ? ['已轉報修', 'info']
                : ['待轉報修', 'warning'];
        }

        return match ($this->status) {
            self::STATUS_IN_PROGRESS => ['進行中', 'primary'],
            self::STATUS_COMPLETED => ['已完成', 'success'],
            self::STATUS_ABORTED => ['已中止', 'dark'],
            default => ['待處理', 'warning'],
        };
    }
}
