<?php

return [
    'unit_types' => [
        'modern_fuel' => 'Modern - Fuel-based',
        'modern_electric_vehicle' => 'Modern - Electric Vehicle',
        'tricycle' => 'Tricycle',
        'electric_vehicle' => 'Electric Vehicle',
        'pedicab' => 'Pedicab',
    ],
    'purposes' => [
        'franchise' => ['label' => 'Franchise Application', 'documents' => ['orcr' => 'OR/CR', 'dep_id' => 'Driver Education Program I.D. (DEP I.D.)'], 'catalog' => 'inactive_franchise'],
        'special_permit' => ['label' => 'Special Permit Application', 'documents' => ['orcr' => 'OR/CR'], 'catalog' => 'special_permit'],
        'mtop_new' => ['label' => 'Motorized Tricycle Operator’s Permit Application (New)', 'documents' => ['orcr' => 'OR/CR', 'franchise' => 'Franchise'], 'catalog' => 'active_franchise'],
        'mtop_renewal' => ['label' => 'Motorized Tricycle Operator’s Permit Application (Renewal)', 'documents' => ['orcr' => 'OR/CR', 'existing_mtop' => 'Existing MTOP'], 'catalog' => 'active_franchise'],
        'pedicab' => ['label' => 'Pedicab Operator’s Permit Application', 'documents' => [], 'catalog' => 'pedicab'],
    ],
    'pedicab_routes' => [],
    'weekdays' => [1, 2, 3, 4, 5],
    'closed_dates' => [],
    'slot_capacity' => 1,
    'half_load_weekdays' => [1, 5],
    'office' => 'CTTMD Office, Cong. Jose Aquino Sr., Libertad, Butuan City, Agusan Del Norte',
    'times' => ['09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30'],
    'consent_version' => 'inspection-booking-v2',
];
