<?php
require_once __DIR__ . "/vendor/autoload.php";

use \fivefilters\Readability\Readability;
use \fivefilters\Readability\Configuration;
use \Masterminds\HTML5;

class Af_Readability extends Plugin {

	/** User-Agent sent instead of the default one for feeds with the "browser_ua_feeds" option */
	const BROWSER_USER_AGENT = "Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0";

	/** @var PluginHost $host */
	private $host;

	function about() {
		return array(null,
			"Try to inline article content using Readability",
			"fox");
	}

	function flags() {
		return array("needs_curl" => true);
	}

	/** @return void */
	function save() {
		$enable_share_anything = checkbox_to_sql_bool($_POST["enable_share_anything"] ?? "");

		$this->host->set($this, "enable_share_anything", $enable_share_anything);

		echo __("Data saved.");
	}

	function init($host)
	{
		$this->host = $host;

		$host->add_hook($host::HOOK_ARTICLE_FILTER, $this);
		$host->add_hook($host::HOOK_PREFS_TAB, $this);
		$host->add_hook($host::HOOK_PREFS_EDIT_FEED, $this);
		$host->add_hook($host::HOOK_PREFS_SAVE_FEED, $this);
		$host->add_hook($host::HOOK_ARTICLE_BUTTON, $this);

		// Note: we have to install the hook even if disabled because init() is being run before plugin data has loaded
		// so we can't check for our storage-set options here
		$host->add_hook($host::HOOK_GET_FULL_TEXT, $this);

		$host->add_filter_action($this, "action_inline", __("Inline content"));
		$host->add_filter_action($this, "action_inline_append", __("Append content"));
	}

	function get_js() {
		return file_get_contents(__DIR__ . "/init.js");
	}

	function hook_article_button($line) {
		return "<i class='material-icons' onclick=\"Plugins.Af_Readability.embed(".$line["id"].")\"
			style='cursor : pointer' title=\"".__('Toggle full article text')."\">description</i>";
	}

	function hook_prefs_tab($args) {
		if ($args != "prefFeeds") return;

		$enable_share_anything = sql_bool_to_bool($this->host->get($this, "enable_share_anything"));

		?>
		<div dojoType='dijit.layout.AccordionPane'
			title="<i class='material-icons'>extension</i> <?= __('Readability settings (af_readability)') ?>">

			<?= format_notice("Enable for specific feeds in the feed editor.") ?>

			<form dojoType='dijit.form.Form'>

				<?= \Controls\pluginhandler_tags($this, "save") ?>

				<script type="dojo/method" event="onSubmit" args="evt">
					evt.preventDefault();
					if (this.validate()) {
						Notify.progress('Saving data...', true);
						xhr.post("backend.php", this.getValues(), (reply) => {
							Notify.info(reply);
						})
					}
				</script>

				<fieldset>
					<label class='checkbox'>
						<?= \Controls\checkbox_tag("enable_share_anything", $enable_share_anything) ?>
						<?= __("Provide full-text services to core code (bookmarklets) and other plugins") ?>
					</label>
				</fieldset>

				<hr/>

				<?= \Controls\submit_tag(__("Save")) ?>
			</form>

			<?php
				/* cleanup */
				$enabled_feeds = $this->filter_unknown_feeds(
					$this->get_stored_array("enabled_feeds"));

				$append_feeds = $this->filter_unknown_feeds(
					$this->get_stored_array("append_feeds"));

				$unhide_feeds = $this->filter_unknown_feeds(
					$this->get_stored_array("unhide_feeds"));

				$browser_ua_feeds = $this->filter_unknown_feeds(
					$this->get_stored_array("browser_ua_feeds"));

				$this->host->set($this, "enabled_feeds", $enabled_feeds);
				$this->host->set($this, "append_feeds", $append_feeds);
				$this->host->set($this, "unhide_feeds", $unhide_feeds);
				$this->host->set($this, "browser_ua_feeds", $browser_ua_feeds);
			?>

			<?php if (count($enabled_feeds) > 0) { ?>
				<hr/>
				<h3><?= __("Currently enabled for (click to edit):") ?></h3>

				<ul class='panel panel-scrollable list list-unstyled'>
					<?php foreach ($enabled_feeds as $f) { ?>
						<li>
							<?php if (Feeds::_has_icon($f)) { ?>
								<img src='<?= Feeds::_get_icon_url($f) ?>' style="max-height: 20px" />
							<?php } else { ?> <i class='material-icons'>rss_feed</i> <?php } ?>
							<a href='#'	onclick="CommonDialogs.editFeed(<?= $f ?>)">
									<?= Feeds::_get_title($f, $this->host->get_owner_uid()) . " " .
										(in_array($f, $append_feeds) ? __("(append)") : "") . " " .
										(in_array($f, $unhide_feeds) ? __("(hidden content)") : "") . " " .
										(in_array($f, $browser_ua_feeds) ? __("(browser User-Agent)") : "") ?>
							</a>
						</li>
					<?php } ?>
				</ul>
			<?php } ?>
		</div>
		<?php
	}

	function hook_prefs_edit_feed($feed_id) {
		$enabled_feeds = $this->get_stored_array("enabled_feeds");
		$append_feeds = $this->get_stored_array("append_feeds");
		$unhide_feeds = $this->get_stored_array("unhide_feeds");
		$browser_ua_feeds = $this->get_stored_array("browser_ua_feeds");
		?>

		<header><?= __("Readability") ?></header>
		<section>
			<fieldset>
				<label class='checkbox'>
					<?= \Controls\checkbox_tag("af_readability_enabled", in_array($feed_id, $enabled_feeds)) ?>
					<?= __('Inline article content') ?>
				</label>
			</fieldset>
			<fieldset>
				<label class='checkbox'>
					<?= \Controls\checkbox_tag("af_readability_append", in_array($feed_id, $append_feeds)) ?>
					<?= __('Append to summary, instead of replacing it') ?>
				</label>
			</fieldset>
			<fieldset>
				<label class='checkbox'>
					<?= \Controls\checkbox_tag("af_readability_unhide", in_array($feed_id, $unhide_feeds)) ?>
					<?= __('Include content hidden with the "hidden" attribute (e.g. client-side paywalls)') ?>
				</label>
			</fieldset>
			<fieldset>
				<label class='checkbox'>
					<?= \Controls\checkbox_tag("af_readability_browser_ua", in_array($feed_id, $browser_ua_feeds)) ?>
					<?= __('Fetch articles with a web browser User-Agent (for sites rejecting the default one)') ?>
				</label>
			</fieldset>
		</section>
		<?php
	}

	function hook_prefs_save_feed($feed_id) {
		$enabled_feeds = $this->get_stored_array("enabled_feeds");
		$append_feeds = $this->get_stored_array("append_feeds");
		$unhide_feeds = $this->get_stored_array("unhide_feeds");
		$browser_ua_feeds = $this->get_stored_array("browser_ua_feeds");

		$enable = checkbox_to_sql_bool($_POST["af_readability_enabled"] ?? "");
		$append = checkbox_to_sql_bool($_POST["af_readability_append"] ?? "");
		$unhide = checkbox_to_sql_bool($_POST["af_readability_unhide"] ?? "");
		$browser_ua = checkbox_to_sql_bool($_POST["af_readability_browser_ua"] ?? "");

		$enable_key = array_search($feed_id, $enabled_feeds);
		$append_key = array_search($feed_id, $append_feeds);
		$unhide_key = array_search($feed_id, $unhide_feeds);
		$browser_ua_key = array_search($feed_id, $browser_ua_feeds);

		if ($enable) {
			if ($enable_key === false) {
				array_push($enabled_feeds, $feed_id);
			}
		} else {
			if ($enable_key !== false) {
				unset($enabled_feeds[$enable_key]);
			}
		}

		if ($append) {
			if ($append_key === false) {
				array_push($append_feeds, $feed_id);
			}
		} else {
			if ($append_key !== false) {
				unset($append_feeds[$append_key]);
			}
		}

		if ($unhide) {
			if ($unhide_key === false) {
				array_push($unhide_feeds, $feed_id);
			}
		} else {
			if ($unhide_key !== false) {
				unset($unhide_feeds[$unhide_key]);
			}
		}

		if ($browser_ua) {
			if ($browser_ua_key === false) {
				array_push($browser_ua_feeds, $feed_id);
			}
		} else {
			if ($browser_ua_key !== false) {
				unset($browser_ua_feeds[$browser_ua_key]);
			}
		}

		$this->host->set($this, "enabled_feeds", $enabled_feeds);
		$this->host->set($this, "append_feeds", $append_feeds);
		$this->host->set($this, "unhide_feeds", $unhide_feeds);
		$this->host->set($this, "browser_ua_feeds", $browser_ua_feeds);
	}

	function hook_article_filter_action($article, $action) {
		switch ($action) {
			case "action_inline":
				return $this->process_article($article, false);
			case "action_append":
				return $this->process_article($article, true);
		}
		return $article;
	}

	/**
	 * Removes the "hidden" attribute from all elements, so that Readability
	 * doesn't discard their content (some sites ship the full article in the
	 * page and only hide part of it with this attribute, e.g. client-side paywalls).
	 */
	private function unhide_content(string $html) : string {
		$html5 = new HTML5(['disable_html_ns' => true]);
		$doc = $html5->loadHTML($html);

		$nodes = (new DOMXPath($doc))->query('//*[@hidden]');

		if (!$nodes || $nodes->length == 0)
			return $html;

		foreach ($nodes as $node) {
			/** @var DOMElement $node */
			$node->removeAttribute('hidden');
		}

		return $html5->saveHTML($doc);
	}

	/**
	 * @param string $url
	 * @param bool $unhide include content hidden with the "hidden" attribute
	 * @param bool $browser_ua fetch with a web browser User-Agent instead of the default one
	 * @return string|false
	 */
	public function extract_content(string $url, bool $unhide = false, bool $browser_ua = false) {

		$fetch_options = [
			"url" => $url,
			"http_accept" => "text/*",
			"type" => "text/html"];

		if ($browser_ua)
			$fetch_options["useragent"] = self::BROWSER_USER_AGENT;

		$tmp = UrlHelper::fetch($fetch_options);

		if ($tmp && mb_strlen($tmp) < 1024 * 500) {
			$tmpdoc = new DOMDocument("1.0", "UTF-8");

			if (!@$tmpdoc->loadHTML('<?xml encoding="UTF-8">' . $tmp))
				return false;

			// this is the worst hack yet :(
			if (strtolower($tmpdoc->encoding) != 'utf-8') {
				$tmp = preg_replace("/<meta.*?charset.*?\/?>/i", "", $tmp);
				if (empty($tmpdoc->encoding)) {
					$tmp = mb_convert_encoding($tmp, 'utf-8');
				} else {
					$tmp = mb_convert_encoding($tmp, 'utf-8', $tmpdoc->encoding);
				}
			}

			try {

				if ($unhide)
					$tmp = $this->unhide_content($tmp);

				$r = new Readability(new Configuration([
					'FixRelativeURLs'      => true,
					'OriginalURL'          => $url,
					'ExtraIgnoredElements' => ['template'],
				]));

				if ($r->parse($tmp)) {

					$tmpxpath = new DOMXPath($r->getDOMDOcument());
					$entries = $tmpxpath->query('(//a[@href]|//img[@src])');

					foreach ($entries as $entry) {
						if ($entry->hasAttribute("href")) {
							$entry->setAttribute("href",
									UrlHelper::rewrite_relative(UrlHelper::$fetch_effective_url, $entry->getAttribute("href")));

						}

						if ($entry->hasAttribute("src")) {
							if ($entry->hasAttribute("data-src")) {
								$src = $entry->getAttribute("data-src");
							} else {
								$src = $entry->getAttribute("src");
							}
							$entry->setAttribute("src",
								UrlHelper::rewrite_relative(UrlHelper::$fetch_effective_url, $src));

						}
					}

					return $r->getContent();
				}

			} catch (Exception $e) {
				return false;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $article
	 * @param bool $append_mode
	 * @return array<string,mixed>
	 * @throws PDOException
	 */
	function process_article(array $article, bool $append_mode) : array {

		$feed_id = $article["feed"]["id"] ?? 0;
		$unhide = in_array($feed_id, $this->get_stored_array("unhide_feeds"));
		$browser_ua = in_array($feed_id, $this->get_stored_array("browser_ua_feeds"));

		$extracted_content = $this->extract_content($article["link"], $unhide, $browser_ua);

		# let's see if there's anything of value in there
		$content_test = trim(strip_tags(Sanitizer::sanitize($extracted_content)));

		if ($content_test) {
			if ($append_mode)
				$article["content"] .= "<hr/>" . $extracted_content;
			else
				$article["content"] = $extracted_content;
		}

		return $article;
	}

	/**
	 * @param string $name
	 * @return array<int|string, mixed>
	 * @throws PDOException
	 * @deprecated
	 */
	private function get_stored_array(string $name) : array {
		return $this->host->get_array($this, $name);
	}

	function hook_article_filter($article) {

		$enabled_feeds = $this->get_stored_array("enabled_feeds");
		$append_feeds = $this->get_stored_array("append_feeds");

		$feed_id = $article["feed"]["id"];

		if (!in_array($feed_id, $enabled_feeds))
			return $article;

		return $this->process_article($article, in_array($feed_id, $append_feeds));

	}

	function hook_get_full_text($link) {
		$enable_share_anything = $this->host->get($this, "enable_share_anything");

		if ($enable_share_anything) {
			$extracted_content = $this->extract_content($link);

			# let's see if there's anything of value in there
			$content_test = trim(strip_tags(Sanitizer::sanitize($extracted_content)));

			if ($content_test) {
				return $extracted_content;
			}
		}

		return false;
	}

	function api_version() {
		return 2;
	}

	/**
	 * @param array<int> $enabled_feeds
	 * @return array<int>
	 * @throws PDOException
	 */
	private function filter_unknown_feeds(array $enabled_feeds) : array {
		$tmp = array();

		foreach ($enabled_feeds as $feed) {

			$sth = $this->pdo->prepare("SELECT id FROM ttrss_feeds WHERE id = ? AND owner_uid = ?");
			$sth->execute([$feed, $_SESSION['uid']]);

			if ($row = $sth->fetch()) {
				array_push($tmp, $feed);
			}
		}

		return $tmp;
	}

	function embed() : void {
		$article_id = (int) $_REQUEST["id"];

		$sth = $this->pdo->prepare("SELECT link FROM ttrss_entries WHERE id = ?");
		$sth->execute([$article_id]);

		$ret = [];

		if ($row = $sth->fetch()) {
			$sth = $this->pdo->prepare("SELECT feed_id FROM ttrss_user_entries WHERE ref_id = ? AND owner_uid = ?");
			$sth->execute([$article_id, $_SESSION['uid']]);

			$feed_id = ($ue = $sth->fetch()) ? $ue["feed_id"] : null;
			$unhide = $feed_id && in_array($feed_id, $this->get_stored_array("unhide_feeds"));
			$browser_ua = $feed_id && in_array($feed_id, $this->get_stored_array("browser_ua_feeds"));

			$ret["content"] = Sanitizer::sanitize($this->extract_content($row["link"], $unhide, $browser_ua));
		}

		print json_encode($ret);
	}

}
