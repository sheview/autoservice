<?php

/*
 * The SLA a ticket gets when its contract does not give one: a job out of contract, or a contract
 * with nothing entered for the ticket's priority (Service\Support\TicketSla). Minutes, counted in
 * the service window: the contract's, else "window" below.
 */
return [
    'defaults' => [
        'critical' => ['response_minutes' => 30, 'resolve_minutes' => 4 * 60],
        'high' => ['response_minutes' => 60, 'resolve_minutes' => 8 * 60],
        'medium' => ['response_minutes' => 4 * 60, 'resolve_minutes' => 24 * 60],
        'low' => ['response_minutes' => 8 * 60, 'resolve_minutes' => 72 * 60],
    ],

    // Business hours of a job with no contract (one of Contract::SERVICE_WINDOWS).
    'window' => '8x5',

    /*
     * The priority of a ticket comes from its title (Service\Support\TitlePriority): staff do not
     * choose it. The titles are those of the picker (lang/th/ui.php tickets.title_presets); any
     * title not listed here — "other", typed by hand — is "default".
     */
    'title_default' => 'medium',
    'title_priorities' => [
        'critical' => [
            'อินเทอร์เน็ตใช้งานไม่ได้',
            'Switch ไม่ทำงาน / ไฟพอร์ตไม่ติด',
            'Router / Firewall ไม่ทำงาน',
            'วงจรเช่า (Leased Line / MPLS) ล่ม',
            'เซิร์ฟเวอร์ล่ม / เข้าใช้งานไม่ได้',
            'ฮาร์ดดิสก์ในเซิร์ฟเวอร์ / RAID เสีย',
            'Storage / NAS ใช้งานไม่ได้',
            'Active Directory / Domain มีปัญหา',
            'แจ้งเตือนอุณหภูมิห้อง Server สูง',
            'เครื่องปรับอากาศห้อง Server ขัดข้อง',
            'ไฟดับ / ไฟตก กระทบอุปกรณ์',
        ],
        'high' => [
            'อินเทอร์เน็ตช้า / หลุดบ่อย',
            'เชื่อมต่อ Wi-Fi ไม่ได้',
            'Access Point ไม่ทำงาน',
            'เชื่อมต่อ VPN ไม่ได้',
            'DNS ใช้งานไม่ได้',
            'เครื่องเปิดไม่ติด',
            'ติดไวรัส / มัลแวร์',
            'เซิร์ฟเวอร์ทำงานช้า / CPU หรือ RAM สูง',
            'พื้นที่ดิสก์เซิร์ฟเวอร์ใกล้เต็ม',
            'Virtual Machine ใช้งานไม่ได้',
            'แบ็กอัปล้มเหลว',
            'ขอกู้คืนข้อมูลจากแบ็กอัป',
            'Shared Folder เข้าไม่ได้ / สิทธิ์ไม่ถูกต้อง',
            'ใบรับรอง SSL / License หมดอายุ',
            'UPS ไม่จ่ายไฟ / แบตเตอรี่ UPS เสื่อม',
            'ลืมรหัสผ่าน / บัญชีถูกล็อก',
            'โปรแกรมบัญชี / ERP ใช้งานไม่ได้',
            'รับ-ส่งอีเมลไม่ได้',
            'ได้รับอีเมลขยะ / อีเมลหลอกลวง (Phishing)',
            'โทรศัพท์ IP Phone / ตู้สาขาใช้งานไม่ได้',
            'เครื่องบันทึก (NVR / DVR) ไม่บันทึกภาพ',
            'เครื่องสแกนลายนิ้วมือ / ระบบเข้า-ออกประตูขัดข้อง',
        ],
        'low' => [
            'ขอเปิดพอร์ต / แก้ไข Firewall Rule',
            'ขอตั้งค่า VLAN',
            'ขอเพิ่มจุด LAN / จุด Wi-Fi',
            'ลง Windows ใหม่',
            'ขอติดตั้งเครื่องใหม่ / ย้ายเครื่อง',
            'ขอย้ายข้อมูลไปเครื่องใหม่',
            'ขออัปเกรด RAM / SSD',
            'หมึก / โทนเนอร์หมด',
            'ขอติดตั้งไดรเวอร์เครื่องพิมพ์',
            'ขอเพิ่มทรัพยากรเซิร์ฟเวอร์ / สร้าง VM ใหม่',
            'ขอสร้างบัญชีผู้ใช้ใหม่',
            'ขอยกเลิกบัญชีผู้ใช้ (พนักงานลาออก)',
            'ขอเพิ่ม / แก้ไขสิทธิ์การใช้งาน',
            'ขอติดตั้งโปรแกรม',
            'ตั้งค่าอีเมลบนมือถือ / Outlook',
            'บำรุงรักษาตามรอบ (PM)',
            'ติดตั้งอุปกรณ์ใหม่',
            'ย้ายจุดติดตั้งอุปกรณ์',
            'ตรวจเช็กอุปกรณ์ / ประเมินการซ่อม',
            'ส่งซ่อม / เคลมประกันกับผู้ผลิต',
            'ขอคำปรึกษา / สอบถามการใช้งาน',
            'สำรวจอุปกรณ์ / ตรวจนับทรัพย์สิน',
            'สำรวจอุปกรณ์ก่อนเริ่มสัญญา / ก่อนติดตั้ง',
            'สำรวจอุปกรณ์เพื่อเสนอราคา / เปลี่ยนทดแทน',
            'สำรวจหน้างาน / จุดติดตั้ง',
            'สำรวจห้อง Server / ตู้ Rack',
            'สำรวจระบบเครือข่าย / จุด LAN และ Wi-Fi',
        ],
    ],
];
