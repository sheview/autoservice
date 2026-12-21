<?php

return [
    'linked_staff' => [
        'enabled' => 'เปิดให้ :name ทำงานที่ :company แล้ว',
        'disabled' => 'ปิดการเข้า :company ของ :name แล้ว',
        'home_company' => 'นี่คือบริษัทหลักของคนนี้ เปิด/ปิดจากหน้านี้ไม่ได้ (แก้ได้ที่หน้าผู้ใช้ของบริษัทนั้น)',
        'saved_many' => 'บันทึกแล้ว :count รายการ',
        'failed_many' => 'บางรายการบันทึกไม่ได้: :list',
    ],

    'staff_pools' => [
        'saved' => 'บันทึกการใช้ช่างร่วมกันแล้ว ระบบเปิดบัญชีให้ทุกคนในกลุ่มเรียบร้อย',
        'deleted' => 'ยกเลิกการใช้ช่างร่วมกันแล้ว บัญชีในบริษัทปลายทางถูกปิดใช้งาน (งานและประวัติยังอยู่)',
        'exists' => 'มีการตั้งค่าคู่บริษัทนี้อยู่แล้ว แก้ไขจากรายการด้านบนได้',
        'fields' => [
            'from_tenant_id' => 'ช่างของบริษัท',
            'to_tenant_id' => 'ทำงานให้บริษัท',
            'roles' => 'บทบาท',
            'is_active' => 'เปิดใช้งาน',
        ],
    ],

    'modules' => [
        'updated' => 'บันทึกโมดูลของ :tenant เรียบร้อยแล้ว',
    ],

    'tenants' => [
        'created' => 'เพิ่มบริษัท :tenant และบัญชีผู้ดูแลเรียบร้อยแล้ว',
        'updated' => 'บันทึกข้อมูลบริษัท :tenant เรียบร้อยแล้ว',
        'deleted' => 'ลบบริษัท :tenant แล้ว ผู้ใช้ของบริษัทนี้เข้าระบบไม่ได้ กู้คืนได้ที่แท็บ "ลบแล้ว"',
        'restored' => 'กู้คืนบริษัท :tenant แล้ว อายุการใช้งานยังหมดอยู่ ต่ออายุได้ที่ปุ่ม "แก้ไข"',
        'delete_not_expired' => 'ลบได้เฉพาะบริษัทที่หมดอายุการใช้งานแล้ว',
        'subdomain_reserved' => 'Subdomain นี้สงวนไว้สำหรับระบบ',
    ],

    'settings' => [
        'updated' => 'บันทึกการตั้งค่าระบบเรียบร้อยแล้ว',
    ],

    'backups' => [
        'saved' => 'บันทึกการตั้งค่าการสำรองข้อมูลเรียบร้อยแล้ว',
        'started' => 'เริ่มสำรองข้อมูลแล้ว ใช้เวลาสักครู่ (ขึ้นกับขนาดข้อมูล) รีเฟรชหน้านี้เพื่อดูไฟล์ใหม่',
        'fields' => [
            'enabled' => 'สำรองข้อมูลอัตโนมัติ',
            'frequency' => 'ความถี่',
            'time' => 'เวลา',
            'weekday' => 'วันในสัปดาห์',
            'monthday' => 'วันที่ของเดือน',
            'keep_days' => 'เก็บทุกชุด (วัน)',
            'keep_weeks' => 'เก็บสัปดาห์ละชุด (สัปดาห์)',
            'keep_months' => 'เก็บเดือนละชุด (เดือน)',
            'max_storage_mb' => 'พื้นที่สูงสุด (MB)',
            'alert_after_days' => 'แจ้งเตือนเมื่อไม่มีชุดใหม่เกิน (วัน)',
        ],
        // On the platform's own alert channels (AlertPlatform).
        'alert' => [
            'failed_title' => '⚠️ สำรองข้อมูลไม่สำเร็จ',
            'failed_body' => 'การสำรองข้อมูลของแพลตฟอร์มล้มเหลว: :error',
            'cleanup_failed_title' => '⚠️ ลบไฟล์สำรองเก่าไม่สำเร็จ',
            'cleanup_failed_body' => 'ลบไฟล์สำรองข้อมูลเก่าตามรอบไม่สำเร็จ พื้นที่อาจเต็ม: :error',
            'stale_title' => '⚠️ ไม่มีการสำรองข้อมูลใหม่',
            'stale_body' => 'ไม่มีไฟล์สำรองข้อมูลใหม่มาเกิน :days วันแล้ว ตรวจสอบว่า scheduler (cron schedule:run) และ queue ทำงานอยู่',
        ],
    ],

    'subscription' => [
        'read_only' => 'บริษัทหมดอายุการใช้งานแล้ว ดูข้อมูลได้อย่างเดียวจนถึงวันที่ :date กรุณาติดต่อผู้ให้บริการเพื่อต่ออายุ',
        'not_started' => 'บริษัทเริ่มใช้งานได้ตั้งแต่วันที่ :date ระหว่างนี้ดูข้อมูลได้อย่างเดียว',
    ],

    // Field names for validation messages.
    'fields' => [
        'name' => 'ชื่อบริษัท',
        'subdomain' => 'Subdomain',
        'status' => 'สถานะ',
        'auth_mode' => 'วิธีเข้าสู่ระบบของพนักงาน',
        'sso_source' => 'บัญชี SSO ของพนักงาน',
        'keycloak_org' => 'Organization ใน Keycloak',
        'subscription_starts_on' => 'วันเริ่มใช้งาน',
        'subscription_ends_on' => 'วันสิ้นสุดการใช้งาน',
        'admin_name' => 'ชื่อผู้ดูแล',
        'admin_email' => 'อีเมลผู้ดูแล',
        'admin_password' => 'รหัสผ่านผู้ดูแล',
        'session_timeout_minutes' => 'เวลาออกจากระบบอัตโนมัติ',
    ],

    // Sharing data between companies
    'purchases' => [
        'for_company' => 'ขอซื้อให้ :company',
        'project' => 'โครงการ :project',
        'sent' => 'ส่งใบขอซื้อให้จัดซื้อกลาง :company แล้ว (:no)',
    ],
    'shares' => [
        'fields' => [
            'abilities' => 'ข้อมูลที่แชร์',
            'roles' => 'บทบาทที่เห็นได้',
            'user_ids' => 'พนักงานที่เห็นได้',
            'branch_ids' => 'สาขาที่แชร์',
            'reason' => 'เหตุผล',
            'expires_on' => 'วันหมดอายุ',
            'company' => 'บริษัท',
            'ticket_id' => 'ใบงาน',
            'items' => 'รายการ',
            'items.*.qty' => 'จำนวน',
            'items.*.due_return_date' => 'วันกำหนดคืน',
            'work_orders' => 'ไฟล์ใบงาน',
            'work_orders.*' => 'ไฟล์ใบงาน',
        ],
        'central' => 'ส่วนกลาง',
        'central_roles' => [
            'central_technician' => 'ช่างส่วนกลาง',
            'central_helpdesk' => 'Helpdesk ส่วนกลาง',
        ],
        'saved' => 'บันทึกการแชร์ :from → :to เรียบร้อยแล้ว',
        'revoked' => 'ยกเลิกการแชร์เรียบร้อยแล้ว',
        'accepted' => 'ยอมรับการแชร์เรียบร้อยแล้ว',
        'not_pending' => 'การแชร์นี้ไม่ได้รอการยอมรับแล้ว',
        'requested' => 'ส่งคำขอ :no ไปที่ :company แล้ว รอผู้อนุมัติของ :company',
        'for_ticket' => '[ใบงาน :no ของ :company]',
        'forwarded_to' => 'ส่งต่อใบงานไปที่ :company เป็นใบงาน :no',
        'forward_moved' => ':company: ใบงาน :no เปลี่ยนสถานะเป็น ":status" (โดย :by)',
        'job_required' => 'การขอเบิกจากบริษัทอื่นต้องระบุใบงาน หรือแนบไฟล์ใบงาน',
        'ticket_unknown' => 'ไม่พบใบงานนี้ หรือใบงานปิดไปแล้ว',
    ],

    'security' => [
        'lookup_misses' => 'พบการค้นหาสถานะงานซ่อมที่ไม่พบข้อมูล :count ครั้งภายใน :minutes นาที จาก IP :ip (อาจเป็นการไล่เดาเลขที่)',
        'captcha_failed' => 'กรุณายืนยันว่าไม่ใช่โปรแกรมอัตโนมัติ แล้วลองอีกครั้ง',
    ],
    // Why an item is asked for (issue/loan lines, purchase items).
    'item_purpose' => [
        'options' => [
            'replace' => 'ทดแทน',
            'customer_swap' => 'เปลี่ยนให้ลูกค้า',
            'project_spare' => 'สำรองในโครงการ',
            'delivery' => 'ส่งมอบงาน',
            'other' => 'อื่น ๆ',
        ],
        'evidence_required' => 'ต้องแนบรูปหรือกรอก S/N ของเครื่องที่เสีย',
        'project_required' => 'กรุณาเลือกโครงการ (สัญญา MA) ของลูกค้ารายนี้',
        'fields' => [
            'purpose' => 'วัตถุประสงค์',
            'purpose_other' => 'วัตถุประสงค์ (ระบุ)',
            'for_internal' => 'ใช้ภายในบริษัท',
            'customer_name' => 'ลูกค้า',
            'contract_id' => 'โครงการ (สัญญา MA)',
            'ticket_id' => 'ใบงาน',
            'replaced_serial' => 'S/N เครื่องที่เสีย',
            'replaced_photo' => 'รูปเครื่องที่เสีย',
        ],
    ],
];
