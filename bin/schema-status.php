<?php
declare(strict_types=1);

// Read-only SQL inspection. This does not apply, repair, or adopt any schema.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Database\Database;
use BidSquare\Repositories\MarketplaceRepository as Store;
use BidSquare\Support\Environment;
use BidSquare\Support\Logger;

try{
    Environment::load(dirname(__DIR__).'/.env');
    $config=AppConfig::fromEnvironment();
    $pdo=(Database::getInstance($config,new Logger(dirname(__DIR__).'/storage/logs',$config->logRetentionDays())))->connect();
    $tables=Store::all($pdo,'SELECT table_name,engine FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY table_name');
    $migrations=array();
    foreach($tables as $table){if($table['table_name']==='schema_migrations'){$migrations=Store::all($pdo,'SELECT migration_id,applied_at FROM schema_migrations ORDER BY migration_id');break;}}
    $constraints=Store::all($pdo,'SELECT table_name,constraint_name,constraint_type FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() ORDER BY table_name,constraint_name');
    fwrite(STDOUT,json_encode(array('database'=>$config->databaseName(),'migrations'=>$migrations,'tables'=>$tables,'constraints'=>$constraints),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
    fwrite(STDERR,"Inventory only: compare SHOW CREATE TABLE, columns, checks, indexes, FKs, and triggers against migration source. A ledger entry is not verification.\n");
}catch(Throwable $error){fwrite(STDERR,"Schema inspection failed. No migration was attempted.\n");exit(1);}
