<?php

declare(strict_types=1);

// Invoked only by the disposable database conversation verifier.
return static function (PDO $pdo): void {
    $pdo->exec("INSERT INTO categories (id,name,slug,status) VALUES
        (950,'QA vegetables','qa-vegetables','published'),(951,'QA Kitchen Kits','qa-kitchen-kits','published')");
    $products = [
        [950,951,'Bhindi Masala Kit','bhindi-masala-kit','cut','Ready-to-cook okra masala kit','A quick okra dinner, serves 2',55,100,
            'Okra, tomato, cumin and masala','Heat oil, stir in okra and cook with the spice mix until tender.','bhindi ladyfinger okra'],
        [951,950,'Farm Tomatoes','farm-tomatoes','fresh','Fresh local tomatoes','Whole tomatoes from local farms',39,100,
            'Tomatoes','Rinse and slice before cooking.','tomato tamatar टमाटर'],
        [952,951,'Aloo Gobi Kit','aloo-gobi-kit','cut','Ready-to-cook cauliflower and potato kit','Aloo gobi mix, serves 2',68,100,
            'Cauliflower, potato, cumin, turmeric','Sauté cumin. Add cauliflower and potato with the spices and cook covered until tender.','gobi gobhi cauliflower गोभी आलू'],
        [953,951,'Paneer Bhurji Ready-to-Cook Mix','paneer-bhurji-mix','cut','Fresh chopped paneer bhurji base','Vegetable mix. Add crumbled paneer.',58,100,
            'Tomatoes, onion, capsicum','Sauté the base, add crumbled paneer and cook briefly.','paneer panir पनीर'],
        [954,950,'Baby Spinach','baby-spinach','fresh','Fresh leafy spinach','Raw palak leaves',34,100,
            'Spinach','Rinse thoroughly before using.','palak पालक spinach'],
        [955,950,'Sweet Corn','sweet-corn','fresh','Fresh sweet corn','Whole sweet corn',44,0,
            'Sweet corn','Boil kernels until tender.','corn मक्का'],
        [956,950,'Fresh Carrots','fresh-carrots','fresh','Fresh whole carrots','A crunchy vegetable',32,100,
            'Carrots','Rinse, then slice and sauté.','gajar गाजर carrot'],
    ];
    $prod = $pdo->prepare("INSERT INTO products (id,category_id,name,slug,product_type,status,short_description,description)
        VALUES (?, ?, ?, ?, ?, 'published', ?, ?)");
    $pack = $pdo->prepare("INSERT INTO product_variants (id,product_id,name,weight_kg,price,stock_qty) VALUES (?, ?, ?, ?, ?, ?)");
    $attr = $pdo->prepare("INSERT INTO product_attributes (product_id,attr_key,attr_value) VALUES (?,?,?)");
    foreach ($products as [$id,$category,$label,$slug,$type,$short,$description,$price,$stock,$ingredients,$prep,$tags]) {
        $prod->execute([$id,$category,$label,$slug,$type,$short,$description]);
        $pack->execute([$id,$id,'250 g',0.25,$price,$stock]);
        foreach (['ingredients' => $ingredients, 'preparation' => $prep, 'tags' => $tags,
            'storage' => 'Keep refrigerated. Follow the pack date.'] as $attribute => $value) {
            $attr->execute([$id, $attribute, $value]);
        }
    }
    $pack->execute([960,952,'500 g',0.5,115,100]);
    $pack->execute([961,951,'500 g',0.5,69,100]);
    $pdo->exec("INSERT INTO ai_support_knowledge (question,answer,keywords) VALUES
        ('How are vegetables packed?', 'Fresh vegetables are sent in food-safe packaging.', 'packaging, packed, food-safe'),
        ('Are pickup appointments offered?', 'The online store does not offer a published pickup option.', 'pickup, collect, pickup appointment'),
        ('Do you have a physical shop?', 'Orders are taken on our online storefront.', 'store, shop, open, opening, hours'),
        ('What if a pack is damaged?', 'Contact the support team for assistance with a damaged pack.', 'damage, damaged pack, damaged')");
};
