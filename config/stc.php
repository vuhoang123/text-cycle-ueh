<?php

return [
    'admin_email' => env('ADMIN_EMAIL', 'admin@mail.com'),
    'admin_password' => env('ADMIN_PASSWORD'),
    'campuses' => ['Cơ sở A', 'Cơ sở B', 'Cơ sở C', 'Cơ sở D', 'Cơ sở E', 'Cơ sở H', 'Cơ sở I', 'Cơ sở N', 'Cơ sở V', '144 Phạm Đức Sơn', 'KTX Trần Hưng Đạo', 'KTX Nguyễn Chí Thanh', 'UEH Mekong - Cơ sở 1', 'UEH Mekong - Cơ sở 2', 'UEH Nexus Nha Trang'],
    'demo_data' => (bool) env('DEMO_DATA', false),
    'demo_otp' => (bool) env('DEMO_OTP', false),
    // ponytail: demo values; change only before starting a new semester.
    'contribution_points' => 10,
];
