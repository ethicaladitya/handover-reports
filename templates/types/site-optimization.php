<?php
/**
 * Website optimization report: works out what the cover, the summary page and the sections need. Sections and
 * wording follow the support team's optimization report template.
 *
 * Sets $sections (key => title, in order; drives numbering and the contents list) and $cover (eyebrow, chip, stats,
 * prepared_by, foot) for templates/parts/cover.php.
 *
 * Part of templates/report-pdf.php: included from inside Cleanup_Report_PDF::render_html(), so every variable here is
 * local to that method, not global.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- method scope, not global.
if ( ! defined( 'ABSPATH' ) ) { exit; }

$opt     = $data['opt'];
$avg     = $opt['averages'];
$targets = $opt['targets'];
$reached = $opt['reached'];
$fmt     = [ 'Cleanup_Report_Optimization', 'format_avg' ];
$devices = [ 'mobile' => __( 'Mobile', 'cleanup-report-generator' ), 'desktop' => __( 'Desktop', 'cleanup-report-generator' ) ];

// Score change, e.g. "+28.5".
$gain = static function ( $device ) use ( $avg, $fmt ) {
    $before = $avg[ $device . '_before' ]['avg'];
    $after  = $avg[ $device . '_after' ]['avg'];
    if ( null === $before || null === $after ) {
        return '—';
    }
    $d = $after - $before;
    return ( $d > 0 ? '+' : ( $d < 0 ? '−' : '' ) ) . call_user_func( $fmt, abs( $d ) );
};

$measured     = array_filter( $reached, static function ( $r ) { return null !== $r; } );
$reached_n    = count( array_filter( $measured ) );
$missed       = array_keys( array_filter( $measured, static function ( $r ) { return false === $r; } ) );
$all_measured = count( $measured ) === count( $devices );

$pre_checks  = $opt['checks']['pre'];
$post_checks = $opt['checks']['post'];
$codes       = $opt['codes'];

$sections = array_filter( [
    'scores' => __( 'Performance scores', 'cleanup-report-generator' ),
    'pre'    => __( 'Pre-work checklist', 'cleanup-report-generator' ),
    'steps'  => $has( $opt['steps'] ) || $codes ? __( 'Optimization steps', 'cleanup-report-generator' ) : null,
    'result' => __( 'Optimization result', 'cleanup-report-generator' ),
    'post'   => __( 'Post-work checklist', 'cleanup-report-generator' ),
    'info'   => __( 'Helpful information about the performance', 'cleanup-report-generator' ),
    'code'   => $codes ? __( 'Code added to your site', 'cleanup-report-generator' ) : null,
] );
$num = static function ( $key ) use ( $sections ) { return sprintf( '%02d', array_search( $key, array_keys( $sections ), true ) + 1 ); };
$h2  = static function ( $key ) use ( $sections, $num ) {
    return '<h2><span class="n">' . $num( $key ) . '</span> ' . esc_html( $sections[ $key ] ) . '</h2>';
};

// The cover shows the scores only. Whether the targets were reached is context, given in the report itself (At a
// glance, the scores table and Optimization result), where it can be explained: the targets apply to the averages.
$cover = [
    'eyebrow'     => $type_info['eyebrow'],
    'chip'        => null,
    'report_id'   => false,
    'stats'       => [],
    'prepared_by' => $type_info['prepared_by'],
    'foot'        => __( 'Describes the website\'s performance at the time of the optimization.', 'cleanup-report-generator' ),
];
$stat_labels = [
    'mobile'  => [
        __( 'Mobile average score', 'cleanup-report-generator' ),
        /* translators: %s: average score before the work */
        __( 'Mobile average score, from %s', 'cleanup-report-generator' ),
    ],
    'desktop' => [
        __( 'Desktop average score', 'cleanup-report-generator' ),
        /* translators: %s: average score before the work */
        __( 'Desktop average score, from %s', 'cleanup-report-generator' ),
    ],
];
foreach ( $devices as $device => $label ) {
    $before            = $avg[ $device . '_before' ]['avg'];
    $cover['stats'][] = [
        esc_html( call_user_func( $fmt, $avg[ $device . '_after' ]['avg'] ) ),
        null !== $before ? sprintf( $stat_labels[ $device ][1], call_user_func( $fmt, $before ) ) : $stat_labels[ $device ][0],
    ];
}
