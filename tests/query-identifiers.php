<?php
/**
 * Registered identifier regressions using WordPress's real identifier formatter.
 *
 * Run: php tests/query-identifiers.php [path/to/wordpress]
 */
require __DIR__ . '/query-aggregate-security.php';
require dirname( __DIR__ ) . '/src/Prop.php';

/** Keep fixture hooks inert. */
function do_action( $hook, ...$args ) {}
/** Keep reference hooks inert. */
function do_action_ref_array( $hook, $args ) {}
/** Merge fixture query arguments. */
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
/** Normalize fixture IDs in the same way as WordPress. */
function wp_parse_id_list( $ids ) { return array_unique( array_map( 'absint', wp_parse_list( $ids ) ) ); }
/** Convert a fixture ID to an absolute integer. */
function absint( $value ) { return abs( (int) $value ); }

/** Use real prepare() while keeping string escaping independent of a database connection. */
class Identifier_Test_DB extends wpdb {
	/** Do not connect to a database. */
	public function __construct() { $this->posts = 'wp`posts'; }
	/** Escape fixture values; identifier escaping remains WordPress's implementation. */
	public function _real_escape( $value ) { return $this->add_placeholder_escape( addslashes( (string) $value ) ); }
}
$GLOBALS['wpdb'] = new Identifier_Test_DB();

/** Supply trusted registrations, including names that need identifier quoting. */
class Identifier_Test_Collection {
	public $table = 'wp`records';
	public $cpt = false;
	public $keys = array();
	public $joins = array();
	public $post_map = array( 'post_title' => 'post_title' );
	public $main = array( 'id', 'amount', 'select', "owner'name", 'odd`column' );
	public $props = array();
	/** Return the registered table name. */
	public function get_db_table_name() { return $this->table; }
	/** Return a registered metadata table. */
	public function get_meta_table_name() { return 'wp`meta'; }
	/** Return a registered metadata owner type. */
	public function get_meta_type() { return 'record`owner'; }
	/** Return the registered columns. */
	public function get_known_fields() { return array( 'main' => $this->main, 'post' => array( 'post_title' ), 'meta' => array_keys( $this->props ) ); }
	/** Indicate whether the collection joins WordPress posts. */
	public function is_cpt() { return $this->cpt; }
	/** Supply an inert fixture hook. */
	public function hook_prefix( $hook ) { return 'fixture_' . $hook; }
	/** Supply property metadata for the WHERE builder. */
	public function get_prop( $key ) { return new \Hizzle\Store\Prop( 'fixture', array( 'name' => $key, 'type' => 'varchar' ) ); }
	/** Return metadata field registrations. */
	public function get_props() { return $this->props; }
}

/** Exercise actual clause preparation and field resolution without executing SQL. */
class Identifier_Test_Query extends \Hizzle\Store\Query {
	private $fixture;
	/** Bind the registered collection and its known fields. */
	public function __construct( $fixture ) {
		$this->fixture = $fixture;
		$this->query_vars = array();
		$this->prepare_known_fields();
	}
	/** Resolve the fixture collection. */
	public function get_collection() { return $this->fixture; }
	/** Resolve only registered joins. */
	public function get_joined_collection( $join ) {
		if ( ! isset( $this->fixture->joins[ $join ] ) ) {
			throw new \Hizzle\Store\Store_Exception( 'query_invalid_join', 'Unknown fixture join.' );
		}
		return $this->fixture->joins[ $join ]['fixture'];
	}
	/** Return normalized prepared SQL without running the constructor's query executor. */
	public function sql( $args = array() ) {
		$this->prepare_query( $args );
		return $GLOBALS['wpdb']->remove_placeholder_escape( implode( ' ', array( $this->query_fields, $this->query_from, $this->query_join, $this->query_where, $this->query_groupby, $this->query_orderby, $this->query_limit ) ) );
	}
}

$initial_checks = $GLOBALS['checks'];
$collection = new Identifier_Test_Collection();
$query = new Identifier_Test_Query( $collection );
foreach ( array( 'id' => '`wp``records`.`id`', 'select' => '`wp``records`.`select`', "owner'name" => "`wp``records`.`owner'name`", 'odd`column' => '`wp``records`.`odd``column`', 'post_title' => '`wp``posts`.`post_title`' ) as $field => $expected ) {
	check_aggregate_security( $expected === $query->prefix_field( $field ), 'Registered identifiers must retain their literal names' );
	check_aggregate_security( false !== strpos( $query->sql( array( 'fields' => array( $field ) ) ), 'DISTINCT ' . $expected ), 'Projection must use the quoted registered column' );
}
foreach ( array( 'id, (SELECT 73)', 'missing', 'odd`column; SELECT 73' ) as $field ) {
	check_aggregate_security( false === $query->prefix_field( $field ), 'Quoting must not bypass field registration checks' );
}
$sql = $query->sql();
check_aggregate_security( false !== strpos( $sql, '`wp``records`.* FROM `wp``records`' ), 'FROM and wildcard projection must quote the table, not the wildcard' );
$query->sql( array( 'count_only' => true ) );
check_aggregate_security( 'DISTINCT COUNT(`wp``records`.`id`)' === $query->query_fields, 'Count-only queries must quote qualified IDs' );
$query->sql();
check_aggregate_security( 'DISTINCT COUNT(`wp``records`.`id`)' === $query->count_field, 'Total counts must quote qualified IDs' );
$sql = $query->sql( array( 'fields' => array( 'id' ), 'include' => array( '1) OR 1=1', 2 ), 'orderby' => 'include' ) );
check_aggregate_security( false !== strpos( $sql, '`wp``records`.`id` IN (1,2)' ), 'Include filters must quote IDs and retain integer normalization' );
check_aggregate_security( false !== strpos( $sql, 'FIELD( `wp``records`.`id`, 1,2 )' ), 'Include sorting must use quoted IDs' );
$sql = $query->sql( array( 'exclude' => array( 3 ) ) );
check_aggregate_security( false !== strpos( $sql, '`wp``records`.`id` NOT IN (3)' ), 'Exclude filters must quote IDs' );
$sql = $query->sql( array( 'orderby' => 'select', 'order' => 'ASC' ) );
check_aggregate_security( false !== strpos( $sql, 'ORDER BY `wp``records`.`select` ASC' ), 'Reserved registered column names must sort correctly' );
$collection->cpt = true;
$sql = $query->sql();
check_aggregate_security( false !== strpos( $sql, 'INNER JOIN `wp``posts` ON `wp``records`.`id` = `wp``posts`.`ID`' ), 'CPT joins must quote both sides separately' );
$collection->cpt = false;

$related = new Identifier_Test_Collection();
$related->table = 'wp`orders';
$collection->joins['order`log'] = array( 'fixture' => $related, 'on' => 'id', 'foreign_key' => 'id', 'type' => 'LEFT' );
$sql = $query->sql( array( 'join' => array( 'order`log' ), 'aggregate' => array( 'order`log.amount' => 'SUM' ), 'groupby' => array( 'order`log.id' ), 'extra_fields' => array( 'order`log.amount' ), 'orderby' => 'sum_amount' ) );
foreach ( array( 'LEFT JOIN `wp``orders` AS `order``log` ON `wp``records`.`id` = `order``log`.`id`', 'SUM(`order``log`.`amount`)', '`order``log`.`id` AS `order``log_id`', 'MIN(`order``log`.`amount`) as `order``log_amount`', 'ORDER BY `sum_amount` DESC' ) as $fragment ) {
	check_aggregate_security( false !== strpos( $sql, $fragment ), 'Joined and aggregate SQL must retain: ' . $fragment );
}
check_aggregate_security( '`order``log`.`amount`' === $query->prefix_field( 'order`log__amount' ), 'Expression-style joined references must quote parts separately' );
$sql = $query->sql( array( 'aggregate' => array( 'amount' => array( array( 'function' => 'SUM', 'expression' => 'amount * 2' ) ) ) ) );
check_aggregate_security( false !== strpos( $sql, 'SUM(`wp``records`.`amount` * 2)' ), 'Arithmetic must resolve registered columns through identifier quoting' );

foreach ( array( 'tags', 'lists' ) as $key ) {
	$collection->props[ $key ] = (object) array( 'name' => $key, 'is_meta_key' => true, 'is_meta_key_multiple' => true );
}
$sql = $query->sql( array( 'tags_not' => array( 'test' ) ) );
check_aggregate_security( false !== strpos( $sql, '`wp``records`.`id` NOT IN ( SELECT DISTINCT `record``owner_id` FROM `wp``meta`' ), 'Single metadata exclusions must quote table and ID names' );
check_aggregate_security( false !== strpos( $sql, "`meta_key` = 'tags' AND `meta_value` = 'test'" ), 'Metadata key/value columns must be quoted' );
$sql = $query->sql( array( 'tags_not' => array( 'test' ), 'lists_not' => array( 'test' ) ) );
check_aggregate_security( false !== strpos( $sql, 'NOT EXISTS ( SELECT 1 FROM `wp``meta` WHERE `wp``meta`.`record``owner_id` = `wp``records`.`id`' ), 'Multiple metadata exclusions must quote correlated references' );

echo 'PASS: ' . ( $GLOBALS['checks'] - $initial_checks ) . " registered identifier checks.\n";
