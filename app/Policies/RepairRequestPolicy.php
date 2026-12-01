<?php

namespace App\Policies;

use App\Enums\RepairRequestStatus;
use App\Models\RepairRequest;   // 報修單資料表模型
use App\Models\User;            // 用戶資料表模型

/**
 * 報修單的「歸屬權限」：決定「這位用戶能不能對『這一張』報修單做某件事」。
 *
 * 【為什麼需要它？】身分主檔勾選的權限（repairs.process、repairs.accept…）只回答
 * 「這個身分能不能做這類事」，不管是哪一張單。例如維修人員有「處理維修」權限，
 * 但不該能處理「指派給別人」的案件；教師有「驗收」權限，但不該能驗收「別人報修」的案件。
 * 這支 Policy 補上「這一張單跟你有沒有關係」的檢查，兩層都要通過才能操作：
 *   第一層：路由的 can:權限代碼（身分有沒有開放這類功能）；
 *   第二層：這裡（這張單是不是你的）。
 *
 * 【規則】系統管理員不受限制；其他人：
 * - 檢視（view）：能派工的人（repairs.dispatch）看全部；但驗收階段（待驗收、已結案）除了管理員，
 *   只有跟自己有關的人看得到——連能派工的人也一樣，避免派工的人在這個階段還能改派工／取消一張
 *   已經不是自己在跟的案件（這兩個動作共用這個檢查，見 assign/reassign/edit/update/destroy）。
 * - 查看詳細頁（viewDetail）：和 view 一樣，但不受驗收階段限制——能派工的人後續還是看得到自己
 *   派過的單進度如何，只是不能再對它做動作（只有 repairs.show 用這個，其餘動作一律用 view）。
 * - 開始處理、填維修紀錄（start、fillLog）：只有「被指派的維修人員本人」。
 * - 驗收通過或退回（accept）：只有「報修人本人」；系統轉入、沒有報修人的案件（例如保養 NG 轉報修），
 *   則由有驗收權限的人處理。
 *
 * 使用方式：Controller 裡寫 Gate::authorize('start', $repairRequest)；畫面裡寫
 * $user->can('start', $repairRequest)；列表用 RepairRequest::visibleTo($user) 只撈看得到的。
 * 這個類別放在 app/Policies，Laravel 會依命名（模型名稱 + Policy）自動找到，不用另外註冊。
 */
class RepairRequestPolicy
{
    /** 能看全部報修單的人：系統管理員，以及有「派工」權限的人（要看全部才能派工）。 */
    public static function canSeeAll(User $user): bool
    {
        return $user->isAdmin() || $user->can('repairs.dispatch');
    }

    /** 檢視這張報修單（給會改變案件的動作用）：驗收階段除了管理員，只有跟自己有關的人看得到。 */
    public function view(User $user, RepairRequest $repairRequest): bool
    {
        if (in_array($repairRequest->status, [RepairRequestStatus::PendingReview, RepairRequestStatus::Completed], true)) {
            return $user->isAdmin() || self::isRelated($user, $repairRequest);
        }

        return self::canSeeAll($user) || self::isRelated($user, $repairRequest);
    }

    /** 查看詳細頁（唯讀）：能看全部的人（含能派工的人，不受驗收階段限制），或這張單是自己報修的／指派給自己的／指定給自己驗收的。 */
    public function viewDetail(User $user, RepairRequest $repairRequest): bool
    {
        return self::canSeeAll($user) || self::isRelated($user, $repairRequest);
    }

    /** 跟這張單有關：自己報修的、指派給自己維修的、指定由自己驗收的。 */
    public static function isRelated(User $user, RepairRequest $repairRequest): bool
    {
        return $repairRequest->requester_id === $user->id
            || $repairRequest->assigned_to === $user->id
            || $repairRequest->accepted_by === $user->id;
    }

    /** 開始處理：必須有處理維修權限，而且（管理員或）這張單指派給自己。 */
    public function start(User $user, RepairRequest $repairRequest): bool
    {
        return $user->can('repairs.process')
            && ($user->isAdmin() || $repairRequest->assigned_to === $user->id);
    }

    /** 填寫維修紀錄：規則和「開始處理」一樣。 */
    public function fillLog(User $user, RepairRequest $repairRequest): bool
    {
        return $this->start($user, $repairRequest);
    }

    /** 驗收（通過結案或退回重修）：必須有驗收權限，而且（管理員、或是報修人本人、或這張單沒有報修人）。 */
    public function accept(User $user, RepairRequest $repairRequest): bool
    {
        // 有指定驗收人：只有他（和管理員）能驗收；沒指定：報修人本人驗收。報修人也不存在的舊資料只有管理員能驗收。
        return $user->can('repairs.accept')
            && ($user->isAdmin()
                || ($repairRequest->accepted_by !== null
                    ? $repairRequest->accepted_by === $user->id
                    : $repairRequest->requester_id === $user->id));
    }
}
