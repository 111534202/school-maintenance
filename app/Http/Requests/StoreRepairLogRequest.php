<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreRepairLogRequest extends FormRequest
{
    /**只有有權限填寫這張報修單的維修人員才能送出。
     */
    public function authorize(): bool
    {
        return $this->user()->can(
            'fillLog',
            $this->route('repair_request')
        );
    }

    /**
     * 驗證維修紀錄與零件使用明細。
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // 維修不可能早於報修：開始時間不能早於這張報修單送出的時間（精確到分鐘，因為輸入欄位只有到分鐘）。
        $repairRequest = $this->route('repair_request');
        $submittedAt = $repairRequest?->created_at?->format('Y-m-d H:i') ?? '1971-01-01';

        return [
            'cause' => ['required', 'string', 'max:5000'],
            'resolution' => ['required', 'string', 'max:5000'],
            // 維修時間（開始、結束）都不能晚於「填寫送出的那一刻」；也避免填到 2038 年之後造成資料庫寫入失敗。
            'started_at' => ['required', 'date', 'after:1971-01-01', 'after_or_equal:' . $submittedAt, 'before_or_equal:now'],
            'ended_at' => [
                'required',
                'date',
                'after_or_equal:started_at',
                'after:1971-01-01',
                'before_or_equal:now',
                // 工時欄位最多 999.99 小時，超過會存不進資料庫。
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $start = is_string($this->input('started_at')) ? strtotime($this->input('started_at')) : false;
                    $end = is_string($value) ? strtotime($value) : false;
                    if ($start && $end && ($end - $start) / 3600 > 999.99) {
                        $fail('開始到結束超過 999 小時（約 41 天），請填實際動手維修的時間。');
                    }
                },
            ],

            // 報修時沒有設備：維修人員要補選維修的設備；設備真的沒有編號（例如電燈、門窗）時，改勾「此設備沒有編號」確認。
            // 兩個都沒填就擋下來；有選設備就以設備為準（勾選框不用看）。
            'device_id' => [
                \Illuminate\Validation\Rule::requiredIf(fn () => $repairRequest?->device_id === null && ! $this->boolean('no_device_code')),
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('devices', 'id')->whereNull('deleted_at')->where(fn ($query) => $query->where('status', '<>', 'retired')),
            ],
            'no_device_code' => ['nullable', 'boolean'],

            // 零件使用明細：允許完全不使用零件。
            'part_usages' => ['nullable', 'array'],

            // 每種零件最多選一次，並且必須存在於零件資料表。
            'part_usages.*.part_id' => [
                'nullable',
                'integer',
                'distinct',
                'exists:parts,id',
            ],

            // 有選零件時，數量必須是大於 0 的整數。
            'part_usages.*.quantity' => [
                'nullable',
                'required_with:part_usages.*.part_id',
                'integer',
                'min:1',
            ],

            // 保留舊欄位相容性，不再把它當成正式的庫存扣除依據。
            'parts_used_note' => ['nullable', 'string', 'max:255'],

            // 最多 5 個附件，加起來 5 MB 以內（單檔不另外限制；上限在 App\Support\AttachmentLimit）。
            'attachments' => ['nullable', 'array', 'max:' . \App\Support\AttachmentLimit::MAX_FILES, \App\Support\AttachmentLimit::totalSizeRule()],
            'attachments.*' => [
                'file',
                'mimes:' . \App\Support\AttachmentLimit::MIMES,
            ],
        ];
    }

    /** 時間欄位的錯誤訊息：不要把「now」這種程式用語顯示給使用者。 */
    public function messages(): array
    {
        return [
            'device_id.required' => '這張報修單報修時沒有設備：請選擇維修的設備；設備沒有編號的話，請勾選「此設備沒有編號」。',
            'device_id.exists' => '找不到這台設備，或設備已淘汰、停用，請重新選擇。',
            'started_at.before_or_equal' => ':attribute 不能晚於現在的時間。',
            'ended_at.before_or_equal' => ':attribute 不能晚於現在的時間。',
            'started_at.after_or_equal' => ':attribute 不能早於報修申請的時間（:date）。',
            'started_at.after' => ':attribute 不是合理的日期，請重新選擇。',
            'ended_at.after' => ':attribute 不是合理的日期，請重新選擇。',
        ];
    }
}
