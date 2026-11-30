<?php

namespace Database\Seeders;

use App\Models\Device;
use App\Models\DeviceCategory;
use App\Models\MaintenanceItem;
use App\Models\MaintenancePlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

// 示範用的保養計畫：計畫名稱、掛的設備、保養項目三者要對得起來，而且只掛在使用中的設備上。
class MaintenancePlanSeeder extends Seeder
{
    public function run(): void
    {
        if (MaintenanceItem::query()->doesntExist()) {
            $this->command?->warn('沒有保養項目可供關聯，請先跑 MaintenanceItemSeeder。');

            return;
        }

        // [計畫名稱, 設備編號, 設備類別（沒指定單一設備時用）, 週期天數, 幾天後到期, 保養項目]
        $plans = [
            ['投影機季保養', 'DEV-0002', null, 90, 5, ['濾網清潔', '燈泡亮度與畫面檢查', '電源線與插座安全檢查']],
            ['教室電腦月保養', 'DEV-0001', null, 30, 12, ['系統更新與防毒掃描', '散熱風扇與灰塵清理', '外觀清潔']],
            ['筆電半年保養', 'DEV-0005', null, 180, 30, ['電池健康度檢查', '系統更新與防毒掃描', '外觀清潔']],
            ['螢幕半年檢查', null, '螢幕', 180, 45, ['螢幕顯示與接頭檢查', '電源線與插座安全檢查', '外觀清潔']],
        ];

        foreach ($plans as [$name, $deviceCode, $categoryName, $cycleDays, $dueInDays, $itemNames]) {
            $deviceId = $deviceCode === null ? null : Device::where('device_code', $deviceCode)->value('id');
            $categoryId = $categoryName === null ? null : DeviceCategory::where('name', $categoryName)->value('id');

            // 找不到要掛的設備或類別就略過，不建立沒有對象的計畫。
            if ($deviceId === null && $categoryId === null) {
                continue;
            }

            $nextDue = Carbon::today()->addDays($dueInDays);

            $plan = MaintenancePlan::firstOrCreate(['name' => $name], [
                'device_id' => $deviceId,
                'device_category_id' => $categoryId,
                'cycle_days' => $cycleDays,
                'start_date' => $nextDue->copy()->subDays($cycleDays)->toDateString(),
                'next_due_date' => $nextDue->toDateString(),
                'is_active' => true,
            ]);

            $plan->maintenanceItems()->sync(MaintenanceItem::whereIn('name', $itemNames)->pluck('id')->all());
        }
    }
}
