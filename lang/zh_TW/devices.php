<?php

// i18n：設備主檔（列表、表單、詳細頁、掃描 QR 後的入口頁）。修改這個檔案時，記得同步修改 lang/en/devices.php，
// 兩邊的 key 必須完全一致。（語言檔怎麼用、怎麼新增文字，見 lang/zh_TW/common.php 檔頭。）
return [
    // 設備狀態的顯示名稱（資料庫存的是英文代碼，畫面一律顯示這裡的中文）
    'status' => [
        'normal' => '正常',
        'repairing' => '維修中',
        'retired' => '已淘汰',
        'disabled' => '停用',
    ],

    'index_title' => '設備主檔',
    'add_device' => '新增設備',
    'empty_list' => '尚無符合條件的設備',
    'no_value' => '－',
    'yes' => '是',
    'no' => '否',
    'core_badge' => '核心',
    // 重複報修提醒：近 Device::REPEAT_REPAIR_DAYS 天報修次數達門檻時，顯示在設備主檔與報修看板上。
    'repeat_repair_badge' => '近30天報修:count次',
    'repeat_repair_hint' => '這台設備短期內多次報修，建議優先檢查或評估汰換',
    'no_department' => '未指定部門',

    // QR 貼紙批次列印頁（DeviceController::qrSheet）。
    'qr_sheet' => [
        'button' => '列印 QR 貼紙',
        'title' => '設備 QR 貼紙列印',
        'print' => '列印',
        'back' => '回設備主檔',
        'summary' => '共 :count 張貼紙，約 :pages 頁 A4',
        'too_many' => '符合條件的設備共 :total 台，一次最多印 :limit 張。請先在設備列表加上篩選條件（教室、類別…），分批列印。',
        'tip' => '列印時請選 A4、邊界「預設」、縮放 100%，並關閉「頁首及頁尾」。用 63.5 × 33.9 mm（3×8 共 24 格）標籤紙可直接貼；用一般紙列印再沿虛線剪下也可以。',
        'empty' => '沒有符合條件的設備可以列印。',
    ],

    // 篩選列的文字：欄位名稱、輸入框提示、「全部」選項。
    'filter' => [
        'keyword' => '關鍵字',
        'keyword_placeholder' => '設備編號／資產編號／品牌／型號',
        'classroom' => '教室',
        'classroom_all' => '所有教室',
        'category' => '類別',
        'category_all' => '所有類別',
        'status' => '狀態',
        'status_all' => '所有狀態',
        'only_abnormal' => '目前只顯示異常設備（維修中、已淘汰、停用）',
        'without_disabled' => '目前不顯示已停用的設備',
        'only_in_use' => '目前只顯示使用中的設備（不含已停用、已淘汰）',
    ],

    // 表格欄位標題。
    'table' => [
        'code' => '設備編號',
        'category' => '類別',
        'brand_model' => '品牌／型號',
        'classroom' => '所在教室',
        'status' => '狀態',
        'core' => '核心設備',
        'open_repairs' => '進行中工單',
        'actions' => '操作',
    ],

    // 列表上的連結提示（滑鼠移上去時看到的說明）。
    'links' => [
        'view_repairs' => '到報修看板查看這台設備的進行中報修單',
    ],

    // 按鈕的提示文字（滑鼠移上去時看到的說明）。
    'actions' => [
        'detail' => '詳細',
        'disable' => '停用',
        'restore' => '還原',
    ],

    // 停用前跳出的確認視窗文字。
    'confirm' => [
        'disable' => '確定要停用此設備嗎？',
        'restore' => '確定要還原這台已停用的設備嗎？還原後狀態會回到正常。',
    ],

    // 新增／編輯表單的標題與欄位名稱。
    'form' => [
        'create_title' => '新增設備',
        'edit_title' => '編輯設備',
        'code' => '設備編號',
        'asset_code' => '資產編號',
        'category' => '類別',
        'classroom' => '所在教室',
        'please_select' => '－ 請選擇 －',
        'brand' => '品牌',
        'model' => '型號',
        'serial_number' => '序號',
        'warranty_end_date' => '保固期限',
        'status' => '狀態',
        'is_core' => '核心設備',
    ],

    // 設備詳細頁。
    'show' => [
        'title' => '設備詳細資料',
        'brand_model' => '品牌 / 型號',
        'qr_title' => '設備 QR Code',
        'qr_hint' => '掃描後開啟本設備的自助入口頁，內容只依設備代碼即時查詢，不會寫死教室等資料。',
        'qr_download' => '下載 QR Code',
        'qr_preview' => '預覽入口頁',
        'qr_alt' => '設備 QR Code',
    ],

    // 掃描 QR 後看到的設備入口頁。
    'entry' => [
        'title_suffix' => '設備入口',
        'current_status' => '目前狀態',
        'core_device' => '核心設備',
        'need_help' => '需要協助嗎？',
        'go_repair' => '前往報修',
        'go_repair_unavailable' => '前往報修（功能尚未上線）',
        'go_repair_retired' => '此設備已淘汰，無法報修',
        'view_kb' => '查看自助排除知識庫',
        'tips_title' => '自助排除小提醒：',
        'tip_power' => '先確認電源與連接線是否正常',
        'tip_reboot' => '重新開機一次再測試',
        'tip_report' => '仍無法排除，請使用上方報修按鈕',
    ],

    // 操作成功後顯示的綠色訊息。
    'flash' => [
        'created' => '設備已新增。',
        'updated' => '設備已更新。',
        'disabled' => '設備已停用。（仍列在設備主檔，按「還原」可以取消停用。）',
        'disabled_core' => '設備已停用。它是核心設備，教室「:classroom」暫停預約。（仍列在設備主檔，按「還原」恢復；已換新設備的話，還原後取消「核心設備」再停用。）',
        'restored' => '設備已還原。',
        'not_disabled' => '這台設備沒有被停用，不需要還原。',
    ],
];
