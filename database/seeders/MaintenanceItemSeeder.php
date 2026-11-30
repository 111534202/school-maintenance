<?php

namespace Database\Seeders;

use App\Models\DeviceCategory;
use App\Models\MaintenanceItem;
use Illuminate\Database\Seeder;

// 示範用的保養項目：固定內容，展示時看得懂、每次重建都一樣。
class MaintenanceItemSeeder extends Seeder
{
    public function run(): void
    {
        // 項目名稱 => [適用的設備類別（null = 通用）, 說明, 建議週期天數]
        $items = [
            '濾網清潔' => ['投影機', '清除進風口與濾網的灰塵，避免過熱關機。', 90],
            '燈泡亮度與畫面檢查' => ['投影機', '開機投影，確認亮度、對焦與色彩正常。', 90],
            '電源線與插座安全檢查' => [null, '檢查電源線有無破損、插頭是否鬆脫或發熱。', 180],
            '外觀清潔' => [null, '擦拭機身與接頭周圍，清除灰塵。', 90],
            '系統更新與防毒掃描' => [null, '安裝作業系統更新並執行一次完整掃描。', 30],
            '散熱風扇與灰塵清理' => ['桌上型電腦', '清理機殼內灰塵，確認風扇運轉無異音。', 180],
            '螢幕顯示與接頭檢查' => ['螢幕', '確認畫面無亮點、閃爍，訊號線接頭穩固。', 180],
            '電池健康度檢查' => ['筆電', '查看電池健康度，確認充電正常、外觀未膨脹。', 180],
        ];

        foreach ($items as $name => [$category, $description, $cycleDays]) {
            MaintenanceItem::firstOrCreate(['name' => $name], [
                'device_category_id' => $category === null ? null : DeviceCategory::where('name', $category)->value('id'),
                'description' => $description,
                'default_cycle_days' => $cycleDays,
                'is_active' => true,
            ]);
        }
    }
}
