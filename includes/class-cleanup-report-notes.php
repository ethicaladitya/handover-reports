<?php
/**
 * Review notes: the Buddylead's notes for the author and the author's notes for the Buddylead. Each note has a title
 * (e.g. "Round 1") and rich text, and every note is kept, so the Save & review box shows the whole conversation.
 *
 * Stored in crg_notes_log as [ [ 'kind' => review|author, 'title', 'html', 'by' => user ID, 't' => timestamp ], … ],
 * oldest first. crg_review_notes and crg_author_notes keep the latest note of each kind (the review emails, the
 * "needs changes" notice and the History box read them). Reports saved before 2.8.0 kept only those two, as plain
 * text: they're shown as the first notes until the next note is added, which saves them into the log.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Cleanup_Report_Notes {

    const META = 'crg_notes_log';

    /** Kept per report: the oldest go first. */
    const MAX = 100;

    /** The meta holding the latest note of each kind. */
    const LATEST = [ 'review' => 'crg_review_notes', 'author' => 'crg_author_notes' ];

    /** What a note may contain: the editor's formatting (bold, italic, lists, links) and nothing else. */
    const TAGS = [
        'p'      => [],
        'br'     => [],
        'strong' => [],
        'b'      => [],
        'em'     => [],
        'i'      => [],
        'ul'     => [],
        'ol'     => [],
        'li'     => [],
        'code'   => [],
        'a'      => [ 'href' => [] ],
    ];

    /** Editor settings: small, no media, the same buttons as the report's rich-text fields. */
    const EDITOR = [
        'media_buttons' => false,
        'teeny'         => false,
        'textarea_rows' => 4,
        'tinymce'       => [ 'toolbar1' => 'bold,italic,bullist,numlist,link,unlink', 'toolbar2' => '', 'elementpath' => false ], // no "p" tag path under the editor
        'quicktags'     => [ 'buttons' => 'strong,em,ul,ol,li,link,code' ],
    ];

    /** The report's notes, oldest first (with the notes of a report saved before 2.8.0, if it has no log yet). */
    public static function all( $post_id ) {
        $log = get_post_meta( $post_id, self::META, true );
        if ( is_array( $log ) ) {
            return $log;
        }
        $out = [];
        foreach ( [ 'author' => 'crg_submitted', 'review' => 'crg_reviewed' ] as $kind => $stamp ) {
            $text = trim( (string) get_post_meta( $post_id, self::LATEST[ $kind ], true ) );
            if ( '' === $text ) {
                continue;
            }
            $date  = (string) get_post_meta( $post_id, $stamp . '_date', true ); // site time
            $out[] = [
                'kind'  => $kind,
                'title' => '',
                'html'  => wpautop( esc_html( $text ) ), // saved as plain text before 2.8.0
                'by'    => (int) get_post_meta( $post_id, $stamp . '_by', true ),
                't'     => $date && strtotime( $date ) ? (int) get_gmt_from_date( $date, 'U' ) : 0,
            ];
        }
        usort( $out, static function ( $a, $b ) { return $a['t'] <=> $b['t']; } );
        return $out;
    }

    /** How many notes of this kind the report has. */
    public static function count( $post_id, $kind ) {
        return count( array_filter( self::all( $post_id ), static function ( $n ) use ( $kind ) { return $n['kind'] === $kind; } ) );
    }

    /**
     * A note's HTML, cleaned: only TAGS; links only to http(s) and mailto. The editor sends paragraphs as blank lines
     * (like post content), so they're turned back into <p> and <br> first.
     */
    public static function clean( $html ) {
        $html = wp_kses( wpautop( (string) $html ), self::TAGS, [ 'http', 'https', 'mailto' ] );
        return '' === self::text( $html ) ? '' : trim( $html );
    }

    /** A note as plain text, for the emails and the History box: lists as "- " lines, links as "text (address)". */
    public static function text( $html ) {
        $html = preg_replace_callback(
            '#<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
            static function ( $m ) {
                $label = trim( wp_strip_all_tags( $m[3] ) );
                $url   = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
                return $label === $url || '' === $label ? $url : $label . ' (' . $url . ')';
            },
            (string) $html
        );
        $html = preg_replace( '#<li[^>]*>#i', "\n- ", $html );
        $html = preg_replace( '#<br\s*/?>|</p>|</li>|</ul>|</ol>#i', "\n", $html );
        $text = str_replace( "\u{00A0}", ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ); // the editor's empty line is &nbsp;
        $text = preg_replace( "/[ \t]+\n/", "\n", $text );
        return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
    }

    /** A note with its title, as plain text ("Round 1" on the first line). */
    public static function with_title( array $note ) {
        return trim( ( '' !== $note['title'] ? $note['title'] . "\n" : '' ) . self::text( $note['html'] ) );
    }

    /** The latest note of this kind, or null. */
    public static function latest( $post_id, $kind ) {
        $notes = array_values( array_filter( self::all( $post_id ), static function ( $n ) use ( $kind ) { return $n['kind'] === $kind; } ) );
        return $notes ? end( $notes ) : null;
    }

    /**
     * The note posted with this save, cleaned, or null when none was written. $kind: review or author; the form
     * fields are <latest meta> (the editor) and <latest meta>_title. Only Buddyleads write review notes.
     */
    public static function posted( $kind ) {
        if ( 'review' === $kind && ! Cleanup_Report_Admin::is_buddylead() ) {
            return null;
        }
        $key = self::LATEST[ $kind ];
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- read inside Cleanup_Report_Admin::save_meta(), after its nonce check.
        $html  = isset( $_POST[ $key ] ) ? self::clean( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by self::clean() (wp_kses).
        $title = isset( $_POST[ $key . '_title' ] ) ? mb_substr( trim( sanitize_text_field( wp_unslash( $_POST[ $key . '_title' ] ) ) ), 0, 120 ) : '';
        // phpcs:enable
        return '' === $html ? null : [ 'kind' => $kind, 'title' => $title, 'html' => $html, 'by' => get_current_user_id(), 't' => time() ];
    }

    /** Adds a note to the report's log and makes it the latest of its kind. */
    public static function add( $post_id, array $note ) {
        $log   = self::all( $post_id ); // includes the notes of a report saved before 2.8.0
        $log[] = $note;
        update_post_meta( $post_id, self::META, wp_slash( array_slice( $log, -self::MAX ) ) );
        update_post_meta( $post_id, self::LATEST[ $note['kind'] ], wp_slash( $note['html'] ) );
    }

    /** The notes so far, newest first; the newest is open, the rest fold. */
    public static function render_list( $post_id ) {
        $notes = array_reverse( self::all( $post_id ) );
        if ( ! $notes ) {
            return;
        }
        $kinds = [
            'review' => __( 'Buddylead\'s notes', 'cleanup-report-generator' ),
            'author' => __( 'Notes from the author', 'cleanup-report-generator' ),
        ];
        echo '<div class="crg-notes-log">';
        foreach ( $notes as $i => $note ) {
            $kind  = $kinds[ $note['kind'] ] ?? '';
            $user  = get_userdata( (int) $note['by'] );
            $who   = array_filter( [ $user ? $user->display_name : '', $note['t'] ? wp_date( 'j M Y, H:i', (int) $note['t'] ) : '' ] );
            // Titled: "Round 1", then "Buddylead's notes · name · date". Untitled (before 2.8.0): the kind is the title.
            $title = '' !== $note['title'] ? $note['title'] : $kind;
            $meta  = '' !== $note['title'] ? array_merge( [ $kind ], $who ) : $who;
            printf(
                '<details class="crg-note-box%1$s"%2$s><summary><strong>%3$s</strong><span class="crg-muted">%4$s</span></summary><div class="crg-note-body">%5$s</div></details>',
                'review' === $note['kind'] ? ' is-review' : '',
                0 === $i ? ' open' : '',
                esc_html( $title ),
                esc_html( implode( ' · ', $meta ) ),
                wp_kses( $note['html'], self::TAGS, [ 'http', 'https', 'mailto' ] )
            );
        }
        echo '</div>';
    }

    /** A new note: its title (filled with "Round n") and the editor, empty. */
    public static function render_form( $post_id, $kind, $label ) {
        $key = self::LATEST[ $kind ];
        /* translators: %d: number of the note, e.g. "Round 2" */
        $round = sprintf( __( 'Round %d', 'cleanup-report-generator' ), self::count( $post_id, $kind ) + 1 );
        ?>
        <div class="crg-note-form">
            <label for="<?php echo esc_attr( $key . '_title' ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label>
            <input type="text" id="<?php echo esc_attr( $key . '_title' ); ?>" name="<?php echo esc_attr( $key . '_title' ); ?>" class="widefat" maxlength="120" value="<?php echo esc_attr( $round ); ?>" aria-label="<?php esc_attr_e( 'Note title', 'cleanup-report-generator' ); ?>">
            <?php wp_editor( '', $key, [ 'textarea_name' => $key ] + self::EDITOR ); ?>
        </div>
        <?php
    }
}
