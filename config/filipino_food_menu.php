<?php

function bellavistaFilipinoFoodMenu(): array
{
    return [
        'Breakfast' => [
            'tapsilog' => ['name' => 'Tapsilog', 'description' => 'Beef tapa, garlic rice, and egg'],
            'longsilog' => ['name' => 'Longsilog', 'description' => 'Filipino longganisa, garlic rice, and egg'],
            'tocilog' => ['name' => 'Tocilog', 'description' => 'Filipino tocino, garlic rice, and egg'],
            'champorado' => ['name' => 'Champorado', 'description' => 'Chocolate rice porridge'],
        ],
        'Lunch' => [
            'chicken_adobo' => ['name' => 'Chicken Adobo', 'description' => 'Chicken braised with soy sauce, vinegar, and spices'],
            'pork_sinigang' => ['name' => 'Pork Sinigang', 'description' => 'Pork and vegetables in a tamarind broth'],
            'kare_kare' => ['name' => 'Kare-Kare', 'description' => 'Filipino peanut stew with vegetables'],
            'pinakbet' => ['name' => 'Pinakbet', 'description' => 'Mixed Filipino vegetables with bagoong'],
        ],
        'Dinner' => [
            'pork_sisig' => ['name' => 'Pork Sisig', 'description' => 'Sizzling chopped pork with calamansi'],
            'bistek_tagalog' => ['name' => 'Bistek Tagalog', 'description' => 'Beef with calamansi, soy sauce, and onions'],
            'pancit_bihon' => ['name' => 'Pancit Bihon', 'description' => 'Rice noodles with vegetables'],
            'inihaw_bangus' => ['name' => 'Inihaw na Bangus', 'description' => 'Grilled Filipino milkfish'],
        ],
        'Snacks' => [
            'lumpiang_shanghai' => ['name' => 'Lumpiang Shanghai', 'description' => 'Filipino-style crispy spring rolls'],
            'turon' => ['name' => 'Turon', 'description' => 'Banana and jackfruit wrapped in a crisp roll'],
            'banana_cue' => ['name' => 'Banana Cue', 'description' => 'Caramelized banana on a skewer'],
            'kwek_kwek' => ['name' => 'Kwek-Kwek', 'description' => 'Quail eggs in orange batter'],
        ],
        'Beverages' => [
            'calamansi_juice' => ['name' => 'Calamansi Juice', 'description' => 'Filipino calamansi citrus drink'],
            'sago_gulaman' => ['name' => "Sago't Gulaman", 'description' => 'Iced drink with tapioca pearls and gulaman'],
            'buko_juice' => ['name' => 'Buko Juice', 'description' => 'Fresh young coconut juice'],
            'salabat' => ['name' => 'Salabat', 'description' => 'Filipino ginger tea'],
            'kapeng_barako' => ['name' => 'Kapeng Barako', 'description' => 'Strong Batangas coffee'],
        ],
    ];
}

function buildBellavistaFilipinoFoodOrder(array $submittedOrder, string $removalNote): array
{
    $menu = bellavistaFilipinoFoodMenu();
    $allowedKeys = [];
    foreach ($menu as $items) {
        $allowedKeys = array_merge($allowedKeys, array_keys($items));
    }

    foreach ($submittedOrder as $key => $quantity) {
        if (!in_array((string)$key, $allowedKeys, true) || !is_scalar($quantity) || !preg_match('/^\d+$/', (string)$quantity)) {
            return ['details' => '', 'error' => 'Please choose valid menu quantities.'];
        }
        if ((int)$quantity > 20) {
            return ['details' => '', 'error' => 'The maximum quantity per menu item is 20.'];
        }
    }

    $noteLength = preg_match_all('/./us', $removalNote, $noteCharacters);
    if ($noteLength === false) {
        return ['details' => '', 'error' => 'Please enter a valid removal note.'];
    }
    if ($noteLength > 500) {
        return ['details' => '', 'error' => 'Removal notes must be 500 characters or fewer.'];
    }

    $lines = ['Filipino Food Order'];
    $itemCount = 0;
    foreach ($menu as $category => $items) {
        $categoryLines = [];
        foreach ($items as $key => $item) {
            $quantity = (int)($submittedOrder[$key] ?? 0);
            if ($quantity > 0) {
                $categoryLines[] = "- {$quantity} x {$item['name']}";
                $itemCount += $quantity;
            }
        }
        if ($categoryLines) {
            $lines[] = '';
            $lines[] = strtoupper($category) . ':';
            $lines = array_merge($lines, $categoryLines);
        }
    }

    if ($itemCount === 0) {
        return ['details' => '', 'error' => 'Please select at least one food or beverage.'];
    }

    if (trim($removalNote) !== '') {
        $lines[] = '';
        $lines[] = 'Please remove or omit:';
        $lines[] = trim($removalNote);
    }

    return ['details' => implode("\n", $lines), 'error' => ''];
}
