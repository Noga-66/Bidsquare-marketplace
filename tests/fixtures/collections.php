<?php
declare(strict_types=1);

// Shared test data only. The application reads the active hierarchy from MySQL.
return [
    ['id'=>3, 'parent_id'=>null, 'name'=>'Demo Accessories', 'slug'=>'demo-accessories'],
    ['id'=>2, 'parent_id'=>null, 'name'=>'Demo Electronics', 'slug'=>'demo-electronics'],
    ['id'=>5, 'parent_id'=>null, 'name'=>'Demo Fashion', 'slug'=>'demo-fashion'],
    ['id'=>4, 'parent_id'=>null, 'name'=>'Demo Home and living', 'slug'=>'demo-home-and-living'],
    ['id'=>12, 'parent_id'=>null, 'name'=>'Decorative Arts', 'slug'=>'decorative-arts'],
    ['id'=>16, 'parent_id'=>null, 'name'=>'Antique', 'slug'=>'antique'],
    ['id'=>15, 'parent_id'=>null, 'name'=>'Fine Arts', 'slug'=>'fine-arts'],
    ['id'=>7, 'parent_id'=>5, 'name'=>'Bags', 'slug'=>'bags'],
    ['id'=>8, 'parent_id'=>5, 'name'=>'Shoes', 'slug'=>'shoes'],
    ['id'=>9, 'parent_id'=>2, 'name'=>'Smartphones and smartwatches', 'slug'=>'smartphones-and-smartwatches'],
    ['id'=>10, 'parent_id'=>2, 'name'=>'Computers and accessories', 'slug'=>'computers-and-accessories'],
    ['id'=>11, 'parent_id'=>2, 'name'=>'Tablets and eReaders', 'slug'=>'tablets-and-ereaders'],
    ['id'=>13, 'parent_id'=>5, 'name'=>'Women’s Suits', 'slug'=>'womens-suits'],
    ['id'=>14, 'parent_id'=>5, 'name'=>'Men’s Suits', 'slug'=>'mens-suits'],
];
