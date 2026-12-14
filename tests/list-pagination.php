<?php
declare(strict_types=1);

// Included by run.php; renders real views without database or HTTP access.
runTest('Order, case and administrator lists stop at their final full page', function (): void {
    $views = new \BidSquare\Views\View(dirname(__DIR__) . '/app/Views');
    $order = array('id'=>1, 'buyer_id'=>2, 'purchase_type'=>'fixed', 'status'=>'paid',
        'total'=>'100.00', 'created_at'=>'2026-12-13 12:00:00');
    $case = array('id'=>1, 'order_id'=>1, 'subject'=>'Fixture case', 'kind'=>'return',
        'status'=>'open', 'assigned_to'=>null);
    $fixtures = array(
        array('orders', 'orders', array_fill(0,30,$order), '/orders?page='),
        array('disputes', 'disputes', array_fill(0,30,$case), '/disputes?page='),
        array('admin', 'records', array_fill(0,50,array('id'=>1,'action'=>'fixture.action')), '/admin/manage?section=audit&amp;page='),
    );
    foreach ($fixtures as $fixture) {
        list($view,$key,$rows,$destination) = $fixture;
        foreach (array(false,true) as $hasNextPage) {
            $html = $views->render('marketplace/' . $view, array(
                'title'=>'Fixture list', 'authUser'=>array('id'=>2,'roles'=>array('admin')),
                'csrfToken'=>'fixture-token', 'pageNumber'=>2, 'section'=>'audit',
                $key=>$rows, 'hasNextPage'=>$hasNextPage,
            ));
            check((strpos($html,'href="'.$destination.'3">Next</a>')!==false)===$hasNextPage,
                $view . ' next link ignores whether a following record exists.');
            check(strpos($html,'href="'.$destination.'1">Previous</a>')!==false,
                $view . ' previous link lost its route or section.');
        }
    }
}, $passed, $failed);
