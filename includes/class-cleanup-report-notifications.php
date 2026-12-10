<?php
/**
 * Review emails. When a report is submitted (or resubmitted) for review, each Buddylead gets an email; when a
 * Buddylead sends it back for revision or approves it, the person who submitted it gets one. Nobody is emailed about
 * their own step. Administrators can turn them off in Settings › Review (on by default). Always in English.
 *
 * Plain-text emails through wp_mail(), so they go out however the site sends mail (an SMTP plugin, the host's mailer).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class Cleanup_Report_Notifications {

    const OPTION = 'crg_review_emails';

    /** Are review emails on? (Settings › Review; on unless an administrator turned them off.) */
    public static function enabled() {
        return (bool) get_option( self::OPTION, 1 );
    }

    /** One "review requested" email per report in this window: a writer flipping Draft/Submitted can't spam the Buddyleads. */
    const SUBMIT_THROTTLE = 10 * MINUTE_IN_SECONDS;

    /** Steps waiting to be emailed once the save has finished: [ [ post_id, old, new, notes, actor_id ], … ]. */
    private static $queue = [];

    /**
     * Called when the review status of $post_id changes from $old to $new (Cleanup_Report_Admin::save_meta()), by the
     * current user. $notes: the notes that went with the step (the writer's on submit, the Buddylead's else).
     * The emails go out after the whole save (wp_after_insert_post), so a slow or failing mailer never costs an edit.
     */
    public static function status_changed( $post_id, $old, $new, $notes = '' ) {
        if ( ! self::enabled() || $old === $new || ! in_array( $new, [ 'submitted', 'needs_revision', 'approved' ], true ) ) {
            return;
        }
        if ( ! self::$queue ) {
            add_action( 'wp_after_insert_post', [ __CLASS__, 'send_queued' ], 20 );
        }
        self::$queue[] = [ (int) $post_id, $old, $new, (string) $notes, get_current_user_id() ];
    }

    /** Sends the queued emails. Never throws: a mailer error must not break the save that triggered it. */
    public static function send_queued() {
        $queue       = self::$queue;
        self::$queue = [];
        remove_action( 'wp_after_insert_post', [ __CLASS__, 'send_queued' ], 20 );
        // Always in English, the same for everyone, whatever the site's or anyone's admin language. Switched once for
        // the whole batch; the report types are rebuilt inside it so their labels are English too.
        $switched = switch_to_locale( 'en_US' ); // false when already English: nothing to restore
        if ( $switched ) {
            Cleanup_Report_Types::flush();
        }
        $sent = 0;
        try {
            foreach ( $queue as [ $post_id, $old, $new, $notes, $actor_id ] ) {
                $sent += self::send( $post_id, $old, $new, $notes, $actor_id );
            }
        } catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- best effort: the report is already saved
        } finally {
            if ( $switched ) {
                restore_previous_locale();
                Cleanup_Report_Types::flush(); // back to the user's language for the rest of the request
            }
        }
        return $sent;
    }

    /** The emails for one step. @return int How many were sent. */
    private static function send( $post_id, $old, $new, $notes, $actor_id ) {
        if ( 'submitted' === $new ) {
            $throttle = 'crg_review_mail_' . $post_id;
            if ( 'needs_revision' !== $old && get_transient( $throttle ) ) {
                return 0; // resubmitting after a revision always emails; flipping Draft/Submitted doesn't, for a while
            }
            set_transient( $throttle, 1, self::SUBMIT_THROTTLE );
            // Only those who can still approve: a Buddylead who lost the Editor role stays ticked but can't review.
            $leads      = array_filter( Cleanup_Report_Admin::buddyleads(), [ 'Cleanup_Report_Admin', 'is_buddylead' ] );
            $recipients = array_filter( array_map( 'get_userdata', $leads ) );
        } else {
            $recipients = array_filter( [ self::submitter( $post_id ) ] );
        }
        $actor = get_userdata( $actor_id ) ?: new WP_User( 0 );
        $sent  = 0;
        foreach ( $recipients as $user ) {
            if ( (int) $user->ID === (int) $actor->ID || ! is_email( $user->user_email ) ) {
                continue; // never about your own step
            }
            $mail  = self::compose( $post_id, $old, $new, $notes, $actor, $user );
            $sent += wp_mail( $user->user_email, $mail['subject'], $mail['body'], $mail['headers'] ) ? 1 : 0;
        }
        return $sent;
    }

    /** Who submitted the report for review most recently (stamped on submit), else its author. */
    public static function submitter( $post_id ) {
        $user = get_userdata( (int) get_post_meta( $post_id, 'crg_submitted_by', true ) );
        return $user ?: get_userdata( (int) get_post_field( 'post_author', $post_id ) );
    }

    /** The email for one recipient: [ subject, body, headers ]. */
    public static function compose( $post_id, $old, $new, $notes, $actor, $recipient ) {
        $title = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( wp_specialchars_decode( get_post_field( 'post_title', $post_id ), ENT_QUOTES ) ) ) ); // one line, no markup: it goes in the subject
        $title = '' !== $title ? $title : __( '(no title)', 'cleanup-report-generator' );
        $type  = (string) ( Cleanup_Report_Types::for_report( $post_id )['label'] ?? '' );
        $site  = (string) get_post_meta( $post_id, 'crg_site_url', true );
        $by    = $actor && $actor->ID ? $actor->display_name : __( 'Someone', 'cleanup-report-generator' );
        $link  = admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' );

        if ( 'submitted' === $new && 'needs_revision' === $old ) {
            /* translators: %s: report title */
            $subject = sprintf( __( 'Resubmitted for review: %s', 'cleanup-report-generator' ), $title );
            /* translators: %s: a person's name */
            $intro = sprintf( __( '%s made changes and resubmitted a report for your review.', 'cleanup-report-generator' ), $by );
        } elseif ( 'submitted' === $new ) {
            /* translators: %s: report title */
            $subject = sprintf( __( 'Review requested: %s', 'cleanup-report-generator' ), $title );
            /* translators: %s: a person's name */
            $intro = sprintf( __( '%s submitted a report for your review.', 'cleanup-report-generator' ), $by );
        }
        if ( 'submitted' === $new ) {
            /* translators: %s: a person's name */
            $notes_label = sprintf( __( 'Notes from %s:', 'cleanup-report-generator' ), $by );
            $action      = __( 'Review it:', 'cleanup-report-generator' );
        } elseif ( 'needs_revision' === $new ) {
            /* translators: %s: report title */
            $subject = sprintf( __( 'Changes requested: %s', 'cleanup-report-generator' ), $title );
            /* translators: %s: a person's name */
            $intro       = sprintf( __( '%s sent your report back for revision.', 'cleanup-report-generator' ), $by );
            $notes_label = __( 'What needs changing:', 'cleanup-report-generator' );
            $action      = __( 'Open the report, make the changes and resubmit it:', 'cleanup-report-generator' );
        } else {
            /* translators: %s: report title */
            $subject = sprintf( __( 'Approved: %s', 'cleanup-report-generator' ), $title );
            /* translators: %s: a person's name */
            $intro       = sprintf( __( '%s approved your report. It can now be sent to the member; mark it Completed once it\'s sent.', 'cleanup-report-generator' ), $by );
            /* translators: %s: a person's name */
            $notes_label = sprintf( __( 'Notes from %s:', 'cleanup-report-generator' ), $by );
            $action      = __( 'Open the report:', 'cleanup-report-generator' );
        }

        $lines   = [];
        /* translators: %s: a person's name */
        $lines[] = sprintf( __( 'Hi %s,', 'cleanup-report-generator' ), $recipient->display_name );
        $lines[] = '';
        $lines[] = $intro;
        $lines[] = '';
        /* translators: %s: report title */
        $lines[] = sprintf( __( 'Report: %s', 'cleanup-report-generator' ), $title );
        if ( '' !== $type ) {
            /* translators: %s: report type, e.g. "Malware cleanup" */
            $lines[] = sprintf( __( 'Type: %s', 'cleanup-report-generator' ), $type );
        }
        if ( $site ) {
            /* translators: %s: website address */
            $lines[] = sprintf( __( 'Website: %s', 'cleanup-report-generator' ), $site );
        }
        $notes = trim( (string) $notes );
        if ( '' !== $notes ) {
            $lines[] = '';
            $lines[] = $notes_label;
            $lines[] = $notes;
        }
        $lines[] = '';
        $lines[] = $action;
        $lines[] = $link;
        $lines[] = '';
        $lines[] = '-- ';
        /* translators: %s: URL of Reports › Settings › Review */
        $lines[] = sprintf( __( 'Sent by the report plugin on this site. Administrators can turn these emails off in Reports › Settings › Review: %s', 'cleanup-report-generator' ), Cleanup_Report_Settings::url( 'review' ) );

        $blogname = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
        $headers  = [ 'Content-Type: text/plain; charset=UTF-8' ]; // plain text even where a plugin makes wp_mail send HTML
        if ( $actor && is_email( $actor->user_email ) ) {
            $headers[] = 'Reply-To: ' . $actor->user_email; // a reply goes to the person who took the step
        }
        return [
            'subject' => ( '' !== $blogname ? '[' . $blogname . '] ' : '' ) . $subject,
            'body'    => implode( "\n", $lines ),
            'headers' => $headers,
        ];
    }
}
