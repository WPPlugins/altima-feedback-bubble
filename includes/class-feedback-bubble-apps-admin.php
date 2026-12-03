<?php
/**
 * Admin screen: Feedback → Apps.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Apps admin screen.
 */
class Feedback_Bubble_Apps_Admin {

	/**
	 * Create or revoke an app.
	 */
	public static function handle() {
		if ( ! current_user_can( FEEDBACK_BUBBLE_CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'altima-feedback-bubble' ), 403 );
		}
		check_admin_referer( 'feedback_bubble_app' );
		$back = admin_url( 'admin.php?page=altima-feedback-bubble-apps' );
		$do   = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		if ( 'revoke' === $do ) {
			$id = isset( $_POST['app'] ) ? sanitize_key( $_POST['app'] ) : '';
			Feedback_Bubble_Apps::revoke( $id );
			wp_safe_redirect( add_query_arg( 'feedback_bubble_msg', rawurlencode( __( 'App removed. Its key no longer works; its reports stay in the inbox.', 'altima-feedback-bubble' ) ), $back ) );
			exit;
		}
		$name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$platform = isset( $_POST['platform'] ) ? sanitize_key( $_POST['platform'] ) : 'other';
		if ( '' === trim( $name ) ) {
			wp_safe_redirect( add_query_arg( array( 'feedback_bubble_msg' => rawurlencode( __( 'Please give the app a name.', 'altima-feedback-bubble' ) ), 'feedback_bubble_err' => 1 ), $back ) );
			exit;
		}
		$new = Feedback_Bubble_Apps::create( $name, $platform );
		set_transient( 'feedback_bubble_new_app_' . get_current_user_id(), $new, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'feedback_bubble_msg', rawurlencode( __( 'App added. Copy its key now — it will not be shown again.', 'altima-feedback-bubble' ) ), $back ) );
		exit;
	}

	/**
	 * The screen.
	 */
	public static function page() {
		$apps = Feedback_Bubble_Apps::all();
		$new  = get_transient( 'feedback_bubble_new_app_' . get_current_user_id() );
		if ( $new ) {
			delete_transient( 'feedback_bubble_new_app_' . get_current_user_id() );
		}
		$endpoint = rest_url( Feedback_Bubble_REST::NS . '/app/report' );
		$post     = admin_url( 'admin-post.php' );

		echo '<div class="wrap fbubble-wrap"><h1>' . esc_html__( 'Apps', 'altima-feedback-bubble' ) . '</h1>';
		echo '<p class="fbubble-lead">' . esc_html__( 'Connect your mobile or desktop apps. They send crash reports and in-app feedback straight into this inbox. Repeated crashes are grouped into one report with a count, and a crash that comes back after you resolved it is reopened as a regression.', 'altima-feedback-bubble' ) . '</p>';

		if ( is_array( $new ) && ! empty( $new['key'] ) ) {
			echo '<div class="fbubble-newkey"><p><strong>' . esc_html__( 'The new app key — copy it now, it will not be shown again:', 'altima-feedback-bubble' ) . '</strong></p>';
			echo '<input type="text" readonly class="large-text code fbubble-select-all" id="fbubble-newappkey" value="' . esc_attr( $new['key'] ) . '" /> <button type="button" class="button fbubble-copy" data-target="fbubble-newappkey">' . esc_html__( 'Copy', 'altima-feedback-bubble' ) . '</button>';
			echo '<p class="description">' . esc_html__( 'Store it in the app\'s build configuration (not in source control).', 'altima-feedback-bubble' ) . '</p></div>';
		}

		echo '<div class="fbubble-grid"><div class="fbubble-main">';

		// Registered apps.
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Connected apps', 'altima-feedback-bubble' ) . '</h2>';
		if ( ! $apps ) {
			echo '<p class="description">' . esc_html__( 'No apps yet. Add one on the right.', 'altima-feedback-bubble' ) . '</p>';
		} else {
			echo '<table class="widefat striped fbubble-apps"><thead><tr><th>' . esc_html__( 'App', 'altima-feedback-bubble' ) . '</th><th>' . esc_html__( 'Key', 'altima-feedback-bubble' ) . '</th><th>' . esc_html__( 'Last report', 'altima-feedback-bubble' ) . '</th><th></th></tr></thead><tbody>';
			$platforms = Feedback_Bubble_Apps::platforms();
			foreach ( $apps as $id => $app ) {
				echo '<tr><td><strong>' . esc_html( $app['name'] ) . '</strong><br /><span class="fbubble-sub">' . esc_html( isset( $platforms[ $app['platform'] ] ) ? $platforms[ $app['platform'] ] : $app['platform'] ) . '</span></td>';
				echo '<td><code>' . esc_html( $app['hint'] ) . '</code></td>';
				echo '<td>' . ( ! empty( $app['last_seen'] ) ? esc_html( Feedback_Bubble_Admin::ago( gmdate( 'Y-m-d H:i:s', (int) $app['last_seen'] ) ) ) : '—' ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( $post ) . '">';
				wp_nonce_field( 'feedback_bubble_app' );
				echo '<input type="hidden" name="action" value="feedback_bubble_app" /><input type="hidden" name="do" value="revoke" /><input type="hidden" name="app" value="' . esc_attr( $id ) . '" />';
				echo '<button type="submit" class="button-link fbubble-delete fbubble-confirm" data-confirm="' . esc_attr__( 'Remove this app? Its key stops working immediately.', 'altima-feedback-bubble' ) . '">' . esc_html__( 'Remove', 'altima-feedback-bubble' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		// How to send.
		$curl  = "curl -X POST \"{$endpoint}\" \\\n";
		$curl .= "  -H \"X-Feedback-Bubble-App-Key: \$APP_KEY\" -H \"Content-Type: application/json\" \\\n";
		$curl .= "  -d '{\n";
		$curl .= "    \"kind\": \"crash\",\n";
		$curl .= "    \"app_version\": \"2.4.1\", \"build\": \"241\",\n";
		$curl .= "    \"os\": \"Android\", \"os_version\": \"14\", \"device\": \"Pixel 8\", \"locale\": \"hu_HU\",\n";
		$curl .= "    \"screen\": \"InspectionActivity\",\n";
		$curl .= "    \"exception_type\": \"java.lang.NullPointerException\",\n";
		$curl .= "    \"message\": \"Attempt to invoke virtual method on a null object\",\n";
		$curl .= "    \"stacktrace\": \"java.lang.NullPointerException: ...\\n\\tat com.example.app.Inspection.save(Inspection.kt:42)\",\n";
		$curl .= "    \"breadcrumbs\": [\"Opened inspection 118\", \"Tapped Save\"]\n";
		$curl .= "  }'";

		$kotlin  = "// Application.onCreate(): keep the crash on disk, send it on the next start (the process is dying at crash time).\n";
		$kotlin .= "val crashFile = File(filesDir, \"last-crash.json\")\n";
		$kotlin .= "val previous = Thread.getDefaultUncaughtExceptionHandler()\n";
		$kotlin .= "Thread.setDefaultUncaughtExceptionHandler { thread, e ->\n";
		$kotlin .= "    val json = JSONObject()\n";
		$kotlin .= "        .put(\"kind\", \"crash\")\n";
		$kotlin .= "        .put(\"app_version\", BuildConfig.VERSION_NAME).put(\"build\", BuildConfig.VERSION_CODE.toString())\n";
		$kotlin .= "        .put(\"os\", \"Android\").put(\"os_version\", Build.VERSION.RELEASE)\n";
		$kotlin .= "        .put(\"device\", \"\${Build.MANUFACTURER} \${Build.MODEL}\").put(\"locale\", Locale.getDefault().toString())\n";
		$kotlin .= "        .put(\"exception_type\", e.javaClass.name).put(\"message\", e.message ?: \"\")\n";
		$kotlin .= "        .put(\"stacktrace\", Log.getStackTraceString(e))\n";
		$kotlin .= "    crashFile.writeText(json.toString())\n";
		$kotlin .= "    previous?.uncaughtException(thread, e)\n";
		$kotlin .= "}\n";
		$kotlin .= "if (crashFile.exists()) thread {\n";
		$kotlin .= "    runCatching {\n";
		$kotlin .= "        val c = URL(\"{$endpoint}\").openConnection() as HttpURLConnection\n";
		$kotlin .= "        c.requestMethod = \"POST\"; c.doOutput = true\n";
		$kotlin .= "        c.setRequestProperty(\"Content-Type\", \"application/json\")\n";
		$kotlin .= "        c.setRequestProperty(\"X-Feedback-Bubble-App-Key\", BuildConfig.FEEDBACK_APP_KEY)\n";
		$kotlin .= "        c.outputStream.use { it.write(crashFile.readBytes()) }\n";
		$kotlin .= "        if (c.responseCode in 200..299) crashFile.delete()\n";
		$kotlin .= "    }\n";
		$kotlin .= "}";

		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Send reports from your app', 'altima-feedback-bubble' ) . '</h2>';
		/* translators: %s: endpoint URL. */
		echo '<p>' . esc_html( sprintf( __( 'Endpoint: POST %s', 'altima-feedback-bubble' ), $endpoint ) ) . '</p>';
		echo '<p>' . esc_html__( 'Send the app key in the X-Feedback-Bubble-App-Key header (or as Authorization: Bearer). The body is JSON. Use "kind": "crash" for crashes, or "kind": "feedback" with type, title, description and optionally user_email for an in-app feedback form (send it as multipart form data to attach a "screenshot" image).', 'altima-feedback-bubble' ) . '</p>';
		echo '<h3>curl</h3><pre class="fbubble-code" id="fbubble-curl">' . esc_html( $curl ) . '</pre>';
		echo '<h3>Android (Kotlin)</h3><pre class="fbubble-code" id="fbubble-kotlin">' . esc_html( $kotlin ) . '</pre>';
		echo '<p class="description">' . esc_html__( 'Crashes are grouped by exception type and the first lines of the stack trace, without line numbers, so the same bug stays one report across app versions.', 'altima-feedback-bubble' ) . '</p>';
		echo '</div>';

		echo '</div><div class="fbubble-side">';

		// Add an app.
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Add an app', 'altima-feedback-bubble' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $post ) . '">';
		wp_nonce_field( 'feedback_bubble_app' );
		echo '<input type="hidden" name="action" value="feedback_bubble_app" /><input type="hidden" name="do" value="create" />';
		echo '<p class="fbubble-field"><label for="fbubble-app-name">' . esc_html__( 'Name', 'altima-feedback-bubble' ) . '</label><input type="text" class="widefat" id="fbubble-app-name" name="name" maxlength="80" required /></p>';
		echo '<p class="fbubble-field"><label for="fbubble-app-platform">' . esc_html__( 'Platform', 'altima-feedback-bubble' ) . '</label><select class="widefat" id="fbubble-app-platform" name="platform">';
		foreach ( Feedback_Bubble_Apps::platforms() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		submit_button( __( 'Add app and create its key', 'altima-feedback-bubble' ), 'primary', 'submit', false );
		echo '</form></div>';

		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Privacy', 'altima-feedback-bubble' ) . '</h2><p>' . esc_html__( 'Apps send their version, the operating system, the device model and language, and the crash details. Send a user\'s email only if they agreed to it, and mention crash reporting in your app\'s privacy policy.', 'altima-feedback-bubble' ) . '</p></div>';
		echo '</div></div></div>';
	}
}
