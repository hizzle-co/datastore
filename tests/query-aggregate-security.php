<?php
/**
 * Aggregate SQL identifier regressions against the datastore source.
 *
 * Run: php tests/query-aggregate-security.php [path/to/wordpress]
 */

define( 'ABSPATH', isset( $argv[1] ) ? $argv[1] : dirname( __DIR__, 4 ) );
set_error_handler( function ( $severity, $message, $file, $line ) {
	throw new ErrorException( $message, 0, $severity, $file, $line );
} );

/** Escape SQL strings while deliberately leaving identifier punctuation intact. */
function esc_sql( $value ) { return addslashes( (string) $value ); }
/** Parse the list shapes used by the query builder. */
function wp_parse_list( $value ) { return is_array( $value ) ? $value : preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY ); }
/** Supply a deterministic timezone offset. */
function get_option( $key, $default = false ) { return $default; }
/** The isolated formatter needs no query-filter registration. */
function has_filter( $hook, $callback = false ) { return true; }
/** Escape validation messages. */
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }

// Load the real identifier formatter without constructing a database connection.
require ABSPATH . '/wp-includes/class-wpdb.php';
$GLOBALS['wpdb'] = ( new ReflectionClass( 'wpdb' ) )->newInstanceWithoutConstructor();

require dirname( __DIR__ ) . '/src/Store_Exception.php';
require dirname( __DIR__ ) . '/src/Query.php';

/** Exercise the real aggregate builder without executing database queries. */
class Aggregate_Security_Query extends \Hizzle\Store\Query {
	/** Initialize known columns without invoking the database runner. */
	public function __construct() {}

	/** Restrict fixture references to registered columns, including a joined column. */
	public function prefix_field( $field ) {
		return in_array( $field, array( 'id', 'status', 'created_at', 'amount', 'orders.amount' ), true ) ? 'records.' . $field : false;
	}

	/** Generate aggregate SELECT and GROUP BY clauses. */
	public function build( $aggregate, $groupby = array(), $extra_fields = array() ) {
		$this->query_groupby = '';
		$this->prepare_aggregate_query( compact( 'aggregate', 'groupby', 'extra_fields' ) );
		return $GLOBALS['wpdb']->remove_placeholder_escape( $this->query_fields . ' ' . $this->query_groupby );
	}
}

/** Count assertions and stop immediately on failure. */
function check_aggregate_security( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['checks'];
}

$GLOBALS['checks'] = 0;
$query = new Aggregate_Security_Query();
$case = array( 'case' => array( 'field' => 'status', 'when' => array( 'active' => 1 ), 'else' => 0 ), 'function' => 'SUM' );

// Untrusted punctuation must remain inside a single quoted result name in every sink.
foreach ( array( 'total, (SELECT 73) AS injected', 'total` , (SELECT 73) AS injected -- ', 'total name', 'total.name', "total\n", '0total', 'total%name', "total'name", 'résumé' ) as $alias ) {
	$quoted = '`' . str_replace( '`', '``', $alias ) . '`';
	$sql = $query->build( array( 'id' => array( array( 'function' => 'COUNT', 'as' => $alias ) ) ) );
	check_aggregate_security( "COUNT(records.id) AS $quoted " === $sql, 'Metric aliases must be one literal identifier' );
	$sql = $query->build( array( 'id' => 'COUNT' ), array( 'status' => $alias ) );
	check_aggregate_security( "COUNT(records.id) AS `count_id`, records.status AS $quoted GROUP BY  $quoted" === $sql, 'Grouping must quote the same literal identifier in SELECT and GROUP BY' );
	$sql = $query->build( array( $alias => $case ) );
	check_aggregate_security( "SUM(CASE records.status WHEN 'active' THEN 1 ELSE 0 END) AS $quoted " === $sql, 'CASE aliases must be one literal identifier' );
}

foreach ( array( '', "bad\0alias", array( 'total' ), false ) as $alias ) {
	try {
		$query->build( array( 'id' => array( array( 'function' => 'COUNT', 'as' => $alias ) ) ) );
		throw new RuntimeException( 'Invalid alias accepted' );
	} catch ( \Hizzle\Store\Store_Exception $exception ) {
		check_aggregate_security( 'query_invalid_alias' === $exception->getErrorCode(), 'Malformed aliases must be rejected' );
		check_aggregate_security( 400 === $exception->getErrorData()['status'], 'REST must receive a client error' );
	}
}

$sql = $query->build( array( 'id' => array( array( 'function' => 'COUNT', 'as' => 'select', 'distinct' => true ), 'MAX' ), 'orders.amount' => 'SUM', 'active_total' => $case ), array( 'status' => 'Status_2' ), array( 'amount' ) );
foreach ( array( 'COUNT(DISTINCT records.id) AS `select`', 'MAX(records.id) AS `max_id`', 'SUM(records.orders.amount) AS `sum_orders_amount`', 'END) AS `active_total`', 'records.status AS `Status_2`', 'GROUP BY  `Status_2`', 'MIN(records.amount) as `amount`' ) as $fragment ) {
	check_aggregate_security( false !== strpos( $sql, $fragment ), 'Valid reporting SQL must retain: ' . $fragment );
}

foreach ( array( 'hour', 'day', 'week', 'month', 'year', 'day_of_week' ) as $cast ) {
	$sql = $query->build( array( 'id' => 'COUNT' ), array( 'created_at' => $cast ) );
	check_aggregate_security( false !== strpos( $sql, ' AS `cast_created_at`' ), 'Date grouping must remain supported: ' . $cast );
}
$sql = $query->build( array( 'id' => array( array( 'function' => 'SUM', 'expression' => 'amount * 2', 'as' => '_total' ) ) ), array( 'status' ) );
check_aggregate_security( false !== strpos( $sql, 'SUM(records.amount * 2) AS `_total`' ), 'Arithmetic metrics must remain supported' );
check_aggregate_security( false !== strpos( $sql, 'records.status AS `status`' ), 'Plain grouping must remain supported' );

echo 'PASS: ' . $GLOBALS['checks'] . " aggregate SQL security checks.\n";
