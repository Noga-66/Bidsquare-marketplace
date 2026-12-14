<?php
declare(strict_types=1);

/**
 * Read-only MariaDB schema verification against the currently applied migration prefix.
 * Explicit invocation: php bin/verify-schema.php --verify
 * Only SELECT and SHOW statements are sent. No migration, repair, transaction write,
 * fixture, credential output, application log, or report file is created.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argv !== array($argv[0], '--verify')) {
    fwrite(STDERR, "Usage: php bin/verify-schema.php --verify\nRequires an explicitly configured dedicated database ending _test. Reads schema only.\n");
    exit(2);
}
require dirname(__DIR__) . '/autoload.php';

use BidSquare\Config\AppConfig;
use BidSquare\Support\Environment;

/** Split controlled DDL at a delimiter outside strings/backticks and parentheses. */
function schemaSplit(string $text, string $delimiter): array
{
    $parts = array(); $start = 0; $depth = 0; $quote = null; $length = strlen($text);
    for ($i = 0; $i < $length; $i++) {
        $char = $text[$i];
        if ($quote !== null) {
            if ($char === '\\') { $i++; continue; }
            if ($char === $quote) {
                if ($i + 1 < $length && $text[$i + 1] === $quote) { $i++; }
                else { $quote = null; }
            }
        } elseif ($char === "'" || $char === '"' || $char === '`') { $quote = $char; }
        elseif ($char === '(') { $depth++; }
        elseif ($char === ')') { $depth--; if ($depth < 0) { throw new RuntimeException('Unbalanced DDL parentheses.'); } }
        elseif ($char === $delimiter && $depth === 0) { $parts[] = trim(substr($text, $start, $i - $start)); $start = $i + 1; }
    }
    if ($quote !== null || $depth !== 0) { throw new RuntimeException('Unterminated DDL string/parenthesis.'); }
    $tail = trim(substr($text, $start)); if ($tail !== '') { $parts[] = $tail; }
    return $parts;
}

function schemaClosingParen(string $text, int $opening): int
{
    $depth = 0; $quote = null; $length = strlen($text);
    for ($i = $opening; $i < $length; $i++) {
        $char = $text[$i];
        if ($quote !== null) {
            if ($char === '\\') { $i++; continue; }
            if ($char === $quote) {
                if ($i + 1 < $length && $text[$i + 1] === $quote) { $i++; }
                else { $quote = null; }
            }
        } elseif ($char === "'" || $char === '"' || $char === '`') { $quote = $char; }
        elseif ($char === '(') { $depth++; }
        elseif ($char === ')' && --$depth === 0) { return $i; }
    }
    throw new RuntimeException('Unbalanced constraint expression.');
}

function schemaUnquote(string $token): string
{
    $quote = $token[0]; $value = substr($token, 1, -1);
    $value = str_replace($quote . $quote, $quote, $value);
    return preg_replace_callback('/\\\\(.)/s', static function (array $match): string {
        $escapes = array('0'=>"\0",'n'=>"\n",'r'=>"\r",'t'=>"\t",'b'=>"\x08",'Z'=>"\x1A");
        return $escapes[$match[1]] ?? $match[1];
    }, $value);
}

function schemaType(string $type): string
{
    $type = strtolower(trim($type));
    $type = preg_replace('/\b(tinyint|smallint|mediumint|int|bigint)\s*\([0-9]+\)/', '$1', $type);
    $type = preg_replace('/\s*([(),])\s*/', '$1', $type);
    $type = preg_replace('/\s+/', ' ', $type);
    return $type === 'json' ? 'longtext' : $type;
}

function schemaDefault($value, string $type)
{
    if ($value === null || strcasecmp(trim((string)$value), 'NULL') === 0) { return null; }
    $value = trim((string)$value);
    if (strlen($value) >= 2 && (($value[0] === "'" && substr($value,-1) === "'") || ($value[0] === '"' && substr($value,-1) === '"'))) {
        return 'literal:' . schemaUnquote($value);
    }
    if (preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/', $value)) {
        $negative = $value[0] === '-'; $value = ltrim($value, '+-');
        $parts = explode('.', $value, 2); $whole = ltrim($parts[0], '0'); $fraction = rtrim($parts[1] ?? '', '0');
        $number = ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
        return 'number:' . ($negative && $number !== '0' ? '-' : '') . $number;
    }
    if (preg_match('/\A(?:current_timestamp|current_date|current_time)(?:\(\))?\z/i', $value)) {
        return 'expression:' . strtolower(str_replace('()', '', $value));
    }
    if (preg_match('/\A(?:varchar|char|text|mediumtext|longtext)\b/', $type)) { return 'literal:' . $value; }
    return 'expression:' . strtolower(preg_replace('/\s+/', '', $value));
}

/** Parse CHECKs structurally: redundant parentheses/case/backticks do not mask changed grouping. */
final class SchemaExpressionParser
{
    private $tokens = array(); private $position = 0;

    public function __construct(string $expression)
    {
        $length = strlen($expression);
        for ($i = 0; $i < $length;) {
            $char = $expression[$i];
            if (ctype_space($char)) { $i++; continue; }
            if ($char === "'" || $char === '"' || $char === '`') {
                $start = $i++; $closed = false;
                while ($i < $length) {
                    if ($expression[$i] === '\\') { $i += 2; continue; }
                    if ($expression[$i] === $char) {
                        if ($i + 1 < $length && $expression[$i+1] === $char) { $i += 2; continue; }
                        $i++; $closed = true; break;
                    }
                    $i++;
                }
                if (!$closed) { throw new RuntimeException('Unterminated CHECK literal.'); }
                $literal = schemaUnquote(substr($expression, $start, $i-$start));
                $this->tokens[] = array($char === '`' ? 'word' : 'string', $char === '`' ? strtolower($literal) : $literal);
                continue;
            }
            if (preg_match('/\G([a-zA-Z_][a-zA-Z_0-9]*|[0-9]+(?:\.[0-9]+)?|<>|!=|<=|>=|[(),=<>+*\/%!-])/A', $expression, $match, 0, $i)) {
                $token = $match[1]; $i += strlen($token);
                $this->tokens[] = array(preg_match('/\A[a-zA-Z_]/', $token) ? 'word' : (ctype_digit($token[0]) ? 'number' : 'symbol'), strtolower($token));
                continue;
            }
            throw new RuntimeException('Unsupported CHECK token.');
        }
    }

    private function token(): ?string { return $this->tokens[$this->position][1] ?? null; }
    private function take(): array
    {
        if (!isset($this->tokens[$this->position])) { throw new RuntimeException('Incomplete CHECK expression.'); }
        return $this->tokens[$this->position++];
    }
    private function expect(string $token): void
    {
        if ($this->token() !== $token) { throw new RuntimeException('Unexpected CHECK structure.'); }
        $this->position++;
    }
    public function canonical(): string
    {
        $node = $this->expression(0);
        if ($this->token() !== null) { throw new RuntimeException('Unsupported trailing CHECK expression.'); }
        return json_encode($node, JSON_THROW_ON_ERROR);
    }
    private function expression(int $minimum)
    {
        $first = $this->take(); $value = $first[1];
        if ($value === '(') { $left = $this->expression(0); $this->expect(')'); }
        elseif ($value === 'not' || $value === '!' || $value === '+' || $value === '-') {
            $left = array('unary', $value === '!' ? 'not' : $value, $this->expression($value === 'not' || $value === '!' ? 30 : 70));
        } elseif ($first[0] === 'word' && $this->token() === '(') {
            $this->expect('('); $arguments = array();
            if ($this->token() !== ')') {
                do { $arguments[] = $this->expression(0); if ($this->token() !== ',') { break; } $this->position++; } while (true);
            }
            $this->expect(')'); $left = array('call', $value, $arguments);
        } elseif ($first[0] === 'word' && preg_match('/\A_(?:utf8mb4|utf8|ascii|binary)\z/', $value)
            && ($this->tokens[$this->position][0] ?? '') === 'string') { $left = array('string', $this->take()[1]); }
        elseif (in_array($first[0], array('word','string','number'), true)) { $left = $first; }
        else { throw new RuntimeException('Unsupported CHECK operand.'); }

        $precedence = array('or'=>10,'and'=>20,'='=>40,'!='=>40,'<>'=>40,'<'=>40,'>'=>40,'<='=>40,'>='=>40,'is'=>40,'in'=>40,'between'=>40,'+'=>50,'-'=>50,'*'=>60,'/'=>60,'%'=>60,'div'=>60);
        while (($operator = $this->token()) !== null && isset($precedence[$operator]) && $precedence[$operator] >= $minimum) {
            $this->position++; $binding = $precedence[$operator];
            if ($operator === 'is') {
                $not = $this->token() === 'not'; if ($not) { $this->position++; }
                $this->expect('null'); $left = array($not ? 'is_not_null' : 'is_null', $left); continue;
            }
            if ($operator === 'in') {
                $this->expect('('); $members = array();
                do { $members[] = $this->expression(0); if ($this->token() !== ',') { break; } $this->position++; } while (true);
                $this->expect(')'); $left = array('in', $left, $members); continue;
            }
            if ($operator === 'between') {
                $lower = $this->expression($binding+1); $this->expect('and');
                $left = array('between', $left, $lower, $this->expression($binding+1)); continue;
            }
            $right = $this->expression($binding+1);
            if ($operator === 'and' || $operator === 'or') {
                $children = $left[0] === $operator ? $left[1] : array($left);
                foreach ($right[0] === $operator ? $right[1] : array($right) as $child) { $children[] = $child; }
                $left = array($operator, $children);
            } else { $left = array('binary', $operator === '!=' ? '<>' : $operator, $left, $right); }
        }
        return $left;
    }
}

function schemaCheck(string $expression): array
{
    return array('expression'=>trim($expression), 'canonical'=>(new SchemaExpressionParser($expression))->canonical());
}

function schemaIdentifierList(string $list): array
{
    return array_map(static function (string $name): string {
        $name = trim($name, " \t\r\n`");
        if (!preg_match('/\A[a-zA-Z_][a-zA-Z_0-9]*\z/', $name)) { throw new RuntimeException('Unsupported identifier list.'); }
        return strtolower($name);
    }, schemaSplit($list, ','));
}

function schemaIndex(string $list, bool $unique): array
{
    $columns = array(); $prefixes = array(); $orders = array();
    foreach (schemaSplit($list, ',') as $item) {
        if (!preg_match('/\A`?([a-zA-Z_][a-zA-Z_0-9]*)`?(?:\s*\(([0-9]+)\))?(?:\s+(ASC|DESC))?\z/i', trim($item), $match)) {
            throw new RuntimeException('Unsupported index definition.');
        }
        $columns[] = strtolower($match[1]); $prefixes[] = isset($match[2]) && $match[2] !== '' ? (int)$match[2] : null;
        $orders[] = strtoupper($match[3] ?? 'ASC');
    }
    return array('unique'=>$unique,'columns'=>$columns,'prefixes'=>$prefixes,'orders'=>$orders,'type'=>'BTREE');
}

function schemaRule(string $definition, string $operation): string
{
    if (!preg_match('/\bON\s+' . $operation . '\s+(RESTRICT|CASCADE|SET\s+NULL|NO\s+ACTION)/i', $definition, $match)) { return 'RESTRICT'; }
    $rule = strtoupper(preg_replace('/\s+/', ' ', $match[1]));
    return $rule === 'NO ACTION' ? 'RESTRICT' : $rule;
}

function schemaCreate(string $statement): array
{
    if (!preg_match('/\ACREATE\s+TABLE\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s*\(/i', trim($statement), $match)) { throw new RuntimeException('Unsupported CREATE TABLE.'); }
    $statement = trim($statement); $opening = strpos($statement, '('); $closing = schemaClosingParen($statement, $opening);
    $options = substr($statement, $closing+1);
    if (!preg_match('/\bENGINE\s*=\s*([a-zA-Z0-9_]+)/i', $options, $engine)
        || !preg_match('/\b(?:DEFAULT\s+)?CHARSET\s*=\s*([a-zA-Z0-9_]+)/i', $options, $charset)
        || !preg_match('/\bCOLLATE\s*=\s*([a-zA-Z0-9_]+)/i', $options, $collation)) {
        throw new RuntimeException('Table engine/charset/collation are not explicit.');
    }
    $table = array('name'=>strtolower($match[1]),'engine'=>strtolower($engine[1]),'charset'=>strtolower($charset[1]),
        'collation'=>strtolower($collation[1]),'columns'=>array(),'indexes'=>array(),'foreign_keys'=>array(),'checks'=>array(),'json_columns'=>array());
    foreach (schemaSplit(substr($statement, $opening+1, $closing-$opening-1), ',') as $definition) {
        if (preg_match('/\APRIMARY\s+KEY\s*\((.*)\)\z/is', $definition, $key)) {
            $table['indexes']['PRIMARY'] = schemaIndex($key[1], true); continue;
        }
        if (preg_match('/\A(UNIQUE\s+)?KEY\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s*\((.*)\)\z/is', $definition, $key)) {
            $table['indexes'][$key[2]] = schemaIndex($key[3], trim($key[1]) !== ''); continue;
        }
        if (preg_match('/\ACONSTRAINT\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s+CHECK\s*\(/i', $definition, $check)) {
            $start = strpos($definition, '(', strlen($check[0])-1); $end = schemaClosingParen($definition, $start);
            $table['checks'][$check[1]] = schemaCheck(substr($definition, $start+1, $end-$start-1)); continue;
        }
        if (preg_match('/\ACONSTRAINT\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s+FOREIGN\s+KEY\s*\(([^)]+)\)\s+REFERENCES\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s*\(([^)]+)\)(.*)\z/is', $definition, $foreign)) {
            $table['foreign_keys'][$foreign[1]] = array('columns'=>schemaIdentifierList($foreign[2]),'table'=>strtolower($foreign[3]),
                'references'=>schemaIdentifierList($foreign[4]),'update'=>schemaRule($foreign[5],'UPDATE'),'delete'=>schemaRule($foreign[5],'DELETE'),'match'=>'NONE'); continue;
        }
        if (!preg_match('/\A`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s+([a-zA-Z]+(?:\s*\([0-9]+(?:\s*,\s*[0-9]+)?\))?(?:\s+UNSIGNED)?(?:\s+ZEROFILL)?)(.*)\z/is', $definition, $column)) {
            throw new RuntimeException('Unsupported table definition in ' . $table['name'] . '.');
        }
        $name = strtolower($column[1]); $rawType = strtolower(trim($column[2])); $tail = $column[3]; $type = schemaType($rawType);
        $character = (bool)preg_match('/\A(?:char|varchar|text|tinytext|mediumtext|longtext|json)\b/', $rawType);
        $columnCharset = $character ? $table['charset'] : null; $columnCollation = $character ? $table['collation'] : null;
        if ($rawType === 'json') { $table['json_columns'][] = $name; $columnCharset = 'utf8mb4'; $columnCollation = 'utf8mb4_bin'; }
        if (preg_match('/\bCHARACTER\s+SET\s+([a-zA-Z0-9_]+)/i', $tail, $explicit)) { $columnCharset = strtolower($explicit[1]); }
        if (preg_match('/\bCOLLATE\s+([a-zA-Z0-9_]+)/i', $tail, $explicit)) { $columnCollation = strtolower($explicit[1]); }
        $default = null;
        if (preg_match('/\bDEFAULT\s+(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|[^\s,]+)/i', $tail, $literal)) { $default = schemaDefault($literal[1], $type); }
        $table['columns'][$name] = array('type'=>$type,'nullable'=>!preg_match('/\bNOT\s+NULL\b/i', $tail), 'default'=>$default,
            'charset'=>$columnCharset,'collation'=>$columnCollation,'auto_increment'=>(bool)preg_match('/\bAUTO_INCREMENT\b/i', $tail));
        if (preg_match('/\bPRIMARY\s+KEY\b/i', $tail)) { $table['indexes']['PRIMARY'] = schemaIndex($name, true); }
        if (preg_match('/\bCHECK\s*\(/i', $tail, $inline, PREG_OFFSET_CAPTURE)) {
            $start = strpos($tail, '(', $inline[0][1]); $end = schemaClosingParen($tail, $start);
            // MariaDB expands JSON aliases into LONGTEXT plus a column-named JSON_VALID check.
            $table['checks'][$name] = schemaCheck(substr($tail, $start+1, $end-$start-1));
        }
    }
    foreach ($table['indexes']['PRIMARY']['columns'] ?? array() as $name) { $table['columns'][$name]['nullable'] = false; }
    return $table;
}

function schemaMigrationStatements(string $path): array
{
    $contents = file_get_contents($path);
    if (!is_string($contents)) { throw new RuntimeException('Migration source could not be read.'); }
    // Migration comments occupy complete lines; quoted SQL values are not rewritten.
    $contents = preg_replace('/^[\t ]*--[^\r\n]*/m', '', $contents);
    return schemaSplit($contents, ';');
}

function schemaExpected(array $paths, int $prefix): array
{
    $tables = array(); $roles = array();
    foreach (array_slice($paths, 0, $prefix, true) as $path) {
        foreach (schemaMigrationStatements($path) as $statement) {
            if (preg_match('/\ACREATE\s+TABLE\b/i', $statement)) {
                $table = schemaCreate($statement);
                if (isset($tables[$table['name']])) { throw new RuntimeException('Duplicate source table definition.'); }
                $tables[$table['name']] = $table; continue;
            }
            if (preg_match('/\AALTER\s+TABLE\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s+(.*)\z/is', $statement, $alter)) {
                $name = strtolower($alter[1]);
                if (!isset($tables[$name])) { throw new RuntimeException('Unknown source ALTER target.'); }
                foreach (schemaSplit($alter[2], ',') as $action) {
                    if (preg_match('/\ADROP\s+CONSTRAINT\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\z/i', $action, $drop)) {
                        if (!isset($tables[$name]['checks'][$drop[1]])) { throw new RuntimeException('Unknown source CHECK removal.'); }
                        unset($tables[$name]['checks'][$drop[1]]); continue;
                    }
                    if (preg_match('/\AADD\s+CONSTRAINT\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s+CHECK\s*\(/i', $action, $add)) {
                        if (isset($tables[$name]['checks'][$add[1]])) { throw new RuntimeException('Duplicate source CHECK addition.'); }
                        $start = strpos($action, '(', strlen($add[0])-1); $end = schemaClosingParen($action, $start);
                        if (trim(substr($action, $end+1)) !== '') { throw new RuntimeException('Unsupported trailing CHECK definition.'); }
                        $tables[$name]['checks'][$add[1]] = schemaCheck(substr($action, $start+1, $end-$start-1)); continue;
                    }
                    if (preg_match('/\AADD\s+COLUMN\s+(.*)\z/is', $action, $add)) {
                        $definition = trim($add[1]); $after = null;
                        if (preg_match('/\s+AFTER\s+`?([a-zA-Z_][a-zA-Z_0-9]*)`?\s*\z/i', $definition, $position, PREG_OFFSET_CAPTURE)) {
                            $after = strtolower($position[1][0]); $definition = substr($definition, 0, $position[0][1]);
                        }
                        // Reuse the column parser with the target table's explicit defaults.
                        $parsed = schemaCreate('CREATE TABLE `'.$name.'` ('.$definition.') ENGINE='.$tables[$name]['engine']
                            .' DEFAULT CHARSET='.$tables[$name]['charset'].' COLLATE='.$tables[$name]['collation']);
                        if (count($parsed['columns']) !== 1 || $parsed['indexes'] || $parsed['foreign_keys'] || $parsed['checks']) {
                            throw new RuntimeException('Unsupported source ADD COLUMN definition.');
                        }
                        $column = array_key_first($parsed['columns']);
                        if (isset($tables[$name]['columns'][$column])) { throw new RuntimeException('Duplicate source column addition.'); }
                        if ($after === null) { $tables[$name]['columns'][$column] = $parsed['columns'][$column]; }
                        else {
                            if (!isset($tables[$name]['columns'][$after])) { throw new RuntimeException('Unknown source AFTER column.'); }
                            $columns = array();
                            foreach ($tables[$name]['columns'] as $existing=>$details) {
                                $columns[$existing] = $details;
                                if ($existing === $after) { $columns[$column] = $parsed['columns'][$column]; }
                            }
                            $tables[$name]['columns'] = $columns;
                        }
                        $tables[$name]['json_columns'] = array_merge($tables[$name]['json_columns'], $parsed['json_columns']);
                        continue;
                    }
                    throw new RuntimeException('Unrecognized ALTER action; verifier must be updated before claiming equivalence.');
                }
                continue;
            }
            if (preg_match('/\AINSERT\s+INTO\s+roles\s*\(\s*name\s*\)\s*VALUES\s*(.*)\z/is', $statement, $seed)) {
                foreach (schemaSplit($seed[1], ',') as $row) {
                    if (!preg_match('/\A\(\s*(\'[^\']*\')\s*\)\z/', $row, $value)) { throw new RuntimeException('Unsupported role seed.'); }
                    $roles[] = schemaUnquote($value[1]);
                }
                continue;
            }
            if (preg_match('/\AINSERT\s+INTO\s+schema_migrations\b/i', $statement)) { continue; }
            throw new RuntimeException('Unrecognized migration statement; verifier must be updated before claiming equivalence.');
        }
    }
    return array('tables'=>$tables,'roles'=>$roles);
}

function schemaRows(PDO $pdo, string $sql, array $parameters = array()): array
{
    if (!preg_match('/\A(?:SELECT|SHOW)\b/i', ltrim($sql))) { throw new RuntimeException('Verifier attempted a non-read query.'); }
    $query = $pdo->prepare($sql); $query->execute($parameters); return $query->fetchAll(PDO::FETCH_ASSOC);
}

function schemaMetadata(PDO $pdo, string $database): array
{
    $tables = array();
    foreach (schemaRows($pdo,'SELECT TABLE_NAME AS name,TABLE_TYPE AS kind,ENGINE AS engine,TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME',array($database)) as $row) {
        $tables[$row['name']] = array('name'=>$row['name'],'kind'=>$row['kind'],'engine'=>strtolower($row['engine'] ?? ''),
            'charset'=>explode('_',$row['collation'] ?? '')[0], 'collation'=>strtolower($row['collation'] ?? ''),'columns'=>array(),'indexes'=>array(),'foreign_keys'=>array(),'checks'=>array(),'json_columns'=>array());
    }
    foreach (schemaRows($pdo,'SELECT TABLE_NAME AS tab,COLUMN_NAME AS name,COLUMN_TYPE AS type,IS_NULLABLE AS nullable,COLUMN_DEFAULT AS def,CHARACTER_SET_NAME AS charset,COLLATION_NAME AS collation,EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME,ORDINAL_POSITION',array($database)) as $row) {
        $tables[$row['tab']]['columns'][$row['name']] = array('type'=>schemaType($row['type']),'nullable'=>$row['nullable']==='YES','default'=>schemaDefault($row['def'],schemaType($row['type'])),
            'charset'=>$row['charset'],'collation'=>$row['collation'],'auto_increment'=>stripos($row['extra'],'auto_increment')!==false);
        if (preg_match('/generated|on update/i',$row['extra'])) { $tables[$row['tab']]['columns'][$row['name']]['unexpected_extra'] = $row['extra']; }
    }
    foreach (schemaRows($pdo,'SELECT TABLE_NAME AS tab,INDEX_NAME AS name,NON_UNIQUE AS non_unique,COLUMN_NAME AS col,SUB_PART AS prefix,COLLATION AS ordering,INDEX_TYPE AS typ FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX',array($database)) as $row) {
        $index = &$tables[$row['tab']]['indexes'][$row['name']];
        if (!is_array($index)) { $index=array('unique'=>(int)$row['non_unique']===0,'columns'=>array(),'prefixes'=>array(),'orders'=>array(),'type'=>strtoupper($row['typ'])); }
        $index['columns'][]=$row['col']; $index['prefixes'][]=$row['prefix']===null?null:(int)$row['prefix'];
        $index['orders'][]=$row['ordering']==='D'?'DESC':($row['ordering']==='A'?'ASC':'NONE'); unset($index);
    }
    foreach (schemaRows($pdo,'SELECT k.TABLE_NAME AS tab,k.CONSTRAINT_NAME AS name,k.COLUMN_NAME AS col,k.REFERENCED_TABLE_SCHEMA AS ref_schema,k.REFERENCED_TABLE_NAME AS ref_tab,k.REFERENCED_COLUMN_NAME AS ref_col,r.UPDATE_RULE AS upd,r.DELETE_RULE AS del,r.MATCH_OPTION AS matching FROM information_schema.KEY_COLUMN_USAGE k INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.CONSTRAINT_SCHEMA=? ORDER BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION',array($database)) as $row) {
        $foreign = &$tables[$row['tab']]['foreign_keys'][$row['name']];
        if (!is_array($foreign)) { $foreign=array('columns'=>array(),'table'=>$row['ref_tab'],'references'=>array(),
            'update'=>$row['upd']==='NO ACTION'?'RESTRICT':$row['upd'],'delete'=>$row['del']==='NO ACTION'?'RESTRICT':$row['del'],'match'=>$row['matching']); }
        $foreign['columns'][]=$row['col']; $foreign['references'][]=$row['ref_col'];
        if ($row['ref_schema']!==$database) { $foreign['unexpected_reference_schema']=$row['ref_schema']; } unset($foreign);
    }
    foreach (schemaRows($pdo,'SELECT t.TABLE_NAME AS tab,t.CONSTRAINT_NAME AS name,c.CHECK_CLAUSE AS expression FROM information_schema.TABLE_CONSTRAINTS t INNER JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.CONSTRAINT_SCHEMA=? AND t.CONSTRAINT_TYPE="CHECK" ORDER BY t.TABLE_NAME,t.CONSTRAINT_NAME',array($database)) as $row) {
        $tables[$row['tab']]['checks'][$row['name']] = schemaCheck($row['expression']);
    }
    return $tables;
}

function schemaDisplay($value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
}

function schemaCompare(array $expected, array $actual, string $label): array
{
    $issues = array(); $name = $expected['name'];
    foreach (array('engine','charset','collation') as $property) {
        if ($expected[$property] !== $actual[$property]) { $issues[]="$label $name $property: expected ".schemaDisplay($expected[$property]).', actual '.schemaDisplay($actual[$property]); }
    }
    if (array_keys($expected['columns']) !== array_keys($actual['columns'])) {
        $issues[]="$label $name column names/order: expected ".schemaDisplay(array_keys($expected['columns'])).', actual '.schemaDisplay(array_keys($actual['columns']));
    }
    foreach ($expected['columns'] as $column=>$definition) {
        if (!isset($actual['columns'][$column])) { continue; }
        if ($definition !== $actual['columns'][$column]) { $issues[]="$label $name.$column definition: expected ".schemaDisplay($definition).', actual '.schemaDisplay($actual['columns'][$column]); }
    }
    foreach (array('indexes','foreign_keys') as $category) {
        foreach ($expected[$category] as $key=>$definition) {
            if (!isset($actual[$category][$key])) { $issues[]="$label $name missing $category $key"; }
            elseif ($definition !== $actual[$category][$key]) { $issues[]="$label $name $category $key: expected ".schemaDisplay($definition).', actual '.schemaDisplay($actual[$category][$key]); }
        }
        foreach (array_diff_key($actual[$category],$expected[$category]) as $key=>$definition) {
            $implicit = false;
            if ($category==='indexes' && !$definition['unique'] && $definition['type']==='BTREE') {
                foreach ($expected['foreign_keys'] as $foreignName=>$foreign) {
                    // InnoDB materializes supporting indexes omitted from source. Other extras fail closed.
                    if (($key===$foreignName || $key===$foreign['columns'][0])
                        && $definition===schemaIndex(implode(',',$foreign['columns']),false)) { $implicit=true; break; }
                }
            }
            if (!$implicit) { $issues[]="$label $name unexpected $category $key: ".schemaDisplay($definition); }
        }
    }
    foreach ($expected['checks'] as $key=>$definition) {
        if (!isset($actual['checks'][$key])) { $issues[]="$label $name missing named CHECK $key"; }
        elseif ($definition['canonical'] !== $actual['checks'][$key]['canonical']) {
            $issues[]="$label $name CHECK $key: expected ".schemaDisplay($definition['expression']).', actual '.schemaDisplay($actual['checks'][$key]['expression']);
        }
    }
    foreach (array_diff_key($actual['checks'],$expected['checks']) as $key=>$definition) {
        $jsonAlias = in_array($key,$expected['json_columns'],true)
            && $definition['canonical']===schemaCheck('JSON_VALID('.$key.')')['canonical'];
        if (!$jsonAlias) { $issues[]="$label $name unexpected CHECK $key: ".schemaDisplay($definition['expression']); }
    }
    return $issues;
}

try {
    Environment::load(dirname(__DIR__).'/.env'); $config=AppConfig::fromEnvironment();
    if (!preg_match('/\A[a-zA-Z0-9_]+_test\z/', $config->databaseName())) {
        fwrite(STDERR,"Refused: DB_NAME must explicitly select a dedicated *_test database. No SQL was attempted.\n"); exit(2);
    }
    $paths=array();
    foreach (array('001_phase3_authentication','002_marketplace_listings','003_phase5_auctions','004_phase6_orders','005_phase8_community',
        '006_auction_estimates','007_product_attributes','008_listing_delivery_options') as $id) {
        $paths[$id]=dirname(__DIR__).'/database/migrations/'.$id.'.sql';
    }
    $pdo=new PDO('mysql:host='.$config->databaseHost().';port='.$config->databasePort().';dbname='.$config->databaseName().';charset=utf8mb4',
        $config->databaseUser(),$config->databasePassword(),array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_TIMEOUT=>3));
    $connection=schemaRows($pdo,'SELECT DATABASE() AS db,VERSION() AS version')[0];
    if ($connection['db']!==$config->databaseName()) { throw new RuntimeException('Connected database differs from configured test database.'); }
    $actual=schemaMetadata($pdo,$config->databaseName());
    $applied=isset($actual['schema_migrations'])?array_column(schemaRows($pdo,'SELECT migration_id FROM schema_migrations ORDER BY migration_id'),'migration_id'):array();
    if ($applied!==array_slice(array_keys($paths),0,count($applied))) {
        fwrite(STDERR,'MISMATCH: ledger is not a known contiguous migration prefix: '.schemaDisplay($applied).PHP_EOL); exit(1);
    }
    $expected=schemaExpected($paths,count($applied)); $issues=array();
    foreach (array_diff_key($expected['tables'],$actual) as $name=>$unused) { $issues[]='Missing table '.$name; }
    foreach (array_diff_key($actual,$expected['tables']) as $name=>$unused) { $issues[]='Unexpected/unledgered table '.$name.' (possible partial migration; never rerun automatically)'; }
    foreach ($expected['tables'] as $name=>$table) {
        if (!isset($actual[$name])) { continue; }
        if ($actual[$name]['kind']!=='BASE TABLE') { $issues[]='Expected a base table: '.$name; continue; }
        $issues=array_merge($issues,schemaCompare($table,$actual[$name],'metadata'));
        $create=schemaRows($pdo,'SHOW CREATE TABLE `'.$name.'`')[0];
        $definition=array_values($create)[1];
        $issues=array_merge($issues,schemaCompare($table,schemaCreate($definition),'SHOW CREATE'));
    }
    if (isset($expected['tables']['roles'],$actual['roles'])) {
        $roles=array_column(schemaRows($pdo,'SELECT name FROM roles ORDER BY name'),'name'); $seed=$expected['roles']; sort($seed,SORT_STRING);
        if ($roles!==$seed) { $issues[]='Role seed names: expected '.schemaDisplay($seed).', actual '.schemaDisplay($roles); }
    }
    foreach (schemaRows($pdo,'SELECT TRIGGER_NAME AS name,EVENT_OBJECT_TABLE AS tab FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=?',array($config->databaseName())) as $trigger) {
        $issues[]='Unexpected trigger '.$trigger['name'].' on '.$trigger['tab'].' (none are defined in migration source)';
    }
    if ($issues) {
        fwrite(STDERR,'Schema verification FAILED for '.$config->databaseName().' at prefix '.count($applied).'/'.count($paths).'.'.PHP_EOL);
        foreach ($issues as $issue) { fwrite(STDERR,'MISMATCH: '.$issue.PHP_EOL); }
        fwrite(STDERR,"Read-only verification made no schema or data changes. Preserve the database and inspect drift/partial application before proceeding.\n"); exit(1);
    }
    fwrite(STDOUT,'Schema matches migration prefix '.count($applied).'/'.count($paths).' in '.$config->databaseName().' ('.$connection['version'].').'.PHP_EOL);
    fwrite(STDOUT,'Compared '.count($expected['tables']).' tables: column order/types/nullability/defaults/collations, engines, declared and FK-support indexes, FK targets/rules, named CHECK expressions, SHOW CREATE, and role seeds.'.PHP_EOL);
    if (!$applied) { fwrite(STDOUT,"The dedicated database is empty; no migration is applied.\n"); }
    elseif (count($applied)<count($paths)) { fwrite(STDOUT,"Only the applied prefix is verified; remaining migrations are not applied.\n"); }
    fwrite(STDOUT,"Read-only schema verification is not application, concurrency, security, upload, or browser verification.\n");
} catch (PDOException $error) {
    fwrite(STDERR,"Schema verification could not complete a read-only database query. Check the approved connection, metadata privileges, and schema; no repair was attempted.\n"); exit(1);
} catch (Throwable $error) {
    fwrite(STDERR,'Schema verification stopped: '.$error->getMessage().PHP_EOL.'No schema or data repair was attempted.'.PHP_EOL); exit(1);
}
