<?php
/* WP-CLI: wp apsm check（1.2.0〜） */

if (!defined('ABSPATH')) {
	exit;
}

class APSM_CLI_Command {

	/**
	 * 装飾のクラスが、テーマの表側のCSSと編集画面のCSSの両方にあるかを確かめる。
	 *
	 * 表側のCSSは、テーマ内の .css のうち編集画面用（add_editor_style で登録したもの）以外。
	 * 編集画面用のCSSは、add_editor_style で登録したものと、その中で @import しているテーマ内のCSS（1.2.2〜）。
	 * テーマのURL（?ver= 付きなど）で登録したものも、テーマ内のファイルとして読む（1.2.2〜）。
	 * 表側のCSSを編集画面用のCSSから @import して共有するときは、共有するファイルは表側にも数える。
	 * 命名は --class-pattern を渡したときだけ確かめる（プラグインには特定の命名ルールを持たせない）。
	 * 1つでも × があれば、一覧を出したあと失敗（終了コード1）で終わる。
	 *
	 * ## OPTIONS
	 *
	 * [--class-pattern=<regex>]
	 * : クラス名1つずつが満たす正規表現。区切り文字（/）は付けずに書く。
	 *
	 * [--format=<format>]
	 * : 出力の形式。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp apsm check
	 *     wp apsm check --class-pattern='^(c|u)-[a-z0-9]+(-[a-z0-9]+)*$'
	 *
	 * @when after_wp_load
	 */
	public function check($args, $assoc_args) {
		$pattern = isset($assoc_args['class-pattern']) ? (string) $assoc_args['class-pattern'] : '';
		$format  = isset($assoc_args['format']) ? $assoc_args['format'] : 'table';

		if ($pattern !== '' && @preg_match('/' . str_replace('/', '\/', $pattern) . '/', '') === false) {
			WP_CLI::error('--class-pattern の正規表現が正しくありません。');
		}

		/* テーマの apsm.json が壊れていないか */
		$theme_path = apsm_theme_json_path();
		if ($theme_path !== null) {
			json_decode((string) file_get_contents($theme_path), true);
			if (json_last_error() !== JSON_ERROR_NONE) {
				WP_CLI::error('テーマの apsm.json が読めません（' . json_last_error_msg() . '）: ' . $theme_path);
			}
		}

		$css = $this->collect_css();
		if ($css['editor_files'] === []) {
			WP_CLI::warning('編集画面のCSSが登録されていません（テーマで add_editor_style() を呼んでいるか確認してください）。');
		}

		$rows   = [];
		$failed = 0;
		$labels = ['styles' => 'スタイル', 'blocks' => 'ブロック'];

		foreach (apsm_get_json() as $target => $set) {
			foreach ($labels as $kind => $kind_label) {
				foreach (($set[$kind] ?? []) as $item) {
					$class_list = trim($item['attributes']['class'] ?? '');
					$classes    = $class_list === '' ? [''] : preg_split('/\s+/', $class_list);

					foreach ($classes as $class) {
						$row = [
							'対象'       => $target,
							'種類'       => $kind_label,
							'項目'       => $item['title'],
							'クラス'     => $class === '' ? '（なし）' : $class,
							'表側CSS'    => '-',
							'編集画面CSS' => '-',
							'命名'       => '-',
							'説明'       => isset($item['description']) ? '○' : '-',
						];

						if ($class !== '') {
							$in_front  = $this->has_class($css['front'], $class);
							$in_editor = $this->has_class($css['editor'], $class);
							$row['表側CSS']    = $in_front ? '○' : '×';
							$row['編集画面CSS'] = $in_editor ? '○' : '×';
							if (!$in_front || !$in_editor) {
								$failed++;
							}
							if ($pattern !== '') {
								$ok = (bool) preg_match('/' . str_replace('/', '\/', $pattern) . '/', $class);
								$row['命名'] = $ok ? '○' : '×';
								if (!$ok) {
									$failed++;
								}
							}
						}

						$rows[] = $row;
					}
				}
			}
		}

		WP_CLI::log('設定の出どころ: ' . apsm_get_source() . ($theme_path ? '（テーマ: ' . $theme_path . '）' : ''));
		WP_CLI::log('表側CSS: ' . count($css['front_files']) . 'ファイル／編集画面CSS: ' . count($css['editor_files']) . 'ファイル');

		if ($rows === []) {
			WP_CLI::success('確かめる項目がありません。');
			return;
		}

		WP_CLI\Utils\format_items($format, $rows, array_keys($rows[0]));

		if ($failed > 0) {
			WP_CLI::error($failed . '件の × があります。');
		}
		WP_CLI::success('すべて ○ です。');
	}

	/* テーマ内のCSSを、表側と編集画面用に分けて読む */
	private function collect_css() {
		global $editor_styles;

		$dirs = array_values(array_unique([get_stylesheet_directory(), get_template_directory()]));

		$editor_files = [];
		foreach ((array) $editor_styles as $style) {
			$path = $this->theme_css_path($style, $dirs);
			if ($path) {
				$editor_files[] = $path;
			}
		}
		$editor_files = array_values(array_unique($editor_files));

		/* 編集画面用のCSSの中の @import（テーマ内のCSSだけ）も編集画面用に数える。表側からは外さない */
		$imported = [];
		foreach ($editor_files as $file) {
			foreach ($this->css_imports($file, $dirs) as $path) {
				if (!in_array($path, $editor_files, true)) {
					$imported[] = $path;
				}
			}
		}
		$imported = array_values(array_unique($imported));

		$front_files = [];
		foreach ($dirs as $dir) {
			$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
			foreach ($iterator as $file) {
				$path = $file->getPathname();
				if (strtolower($file->getExtension()) !== 'css') {
					continue;
				}
				if (preg_match('#/(node_modules|vendor|\.git)/#', $path)) {
					continue;
				}
				$real = realpath($path);
				if ($real && !in_array($real, $editor_files, true)) {
					$front_files[] = $real;
				}
			}
		}
		$front_files = array_values(array_unique($front_files));

		$editor_all = array_values(array_unique(array_merge($editor_files, $imported)));

		return [
			'front'        => $this->read_css($front_files),
			'editor'       => $this->read_css($editor_all),
			'front_files'  => $front_files,
			'editor_files' => $editor_all,
		];
	}

	/* add_editor_style に渡された値（テーマからの相対パス、またはテーマのURL）を、テーマ内のファイルのパスにする。外のURLは null */
	private function theme_css_path($style, $dirs) {
		$style = (string) $style;
		if (preg_match('#^(https?:)?//#', $style)) {
			$found = null;
			foreach ([get_stylesheet_directory_uri() => get_stylesheet_directory(), get_template_directory_uri() => get_template_directory()] as $uri => $dir) {
				$uri = preg_replace('#^https?:#', '', $uri);
				$bare = preg_replace('#^https?:#', '', $style);
				if (strpos($bare, $uri . '/') === 0) {
					$found = $dir . '/' . substr($bare, strlen($uri) + 1);
					break;
				}
			}
			if ($found === null) {
				return null;
			}
			$style = $found;
		}
		$style = preg_replace('#[?\#].*$#', '', $style);
		$candidates = (strpos($style, '/') === 0 && is_readable($style)) ? [$style] : [];
		foreach ($dirs as $dir) {
			$candidates[] = $dir . '/' . ltrim($style, '/');
		}
		foreach ($candidates as $candidate) {
			$path = realpath($candidate);
			if ($path && is_readable($path)) {
				return $path;
			}
		}
		return null;
	}

	/* CSSファイルの中の @import のうち、テーマ内のCSSのパス */
	private function css_imports($file, $dirs) {
		$css = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file));
		if (!preg_match_all('#@import\s+(?:url\(\s*)?["\']?([^"\')\s;]+)#i', $css, $m)) {
			return [];
		}
		$out = [];
		foreach ($m[1] as $ref) {
			if (preg_match('#^(https?:)?//#', $ref)) {
				$path = $this->theme_css_path($ref, $dirs);
			} else {
				$path = realpath(dirname($file) . '/' . preg_replace('#[?\#].*$#', '', $ref));
			}
			if ($path && is_readable($path)) {
				$out[] = $path;
			}
		}
		return $out;
	}

	private function read_css($files) {
		$css = '';
		foreach ($files as $path) {
			$css .= "\n" . (string) file_get_contents($path);
		}
		/* コメントの中の記述は数えない */
		return preg_replace('#/\*.*?\*/#s', '', $css);
	}

	private function has_class($css, $class) {
		return (bool) preg_match('/\.' . preg_quote($class, '/') . '(?![A-Za-z0-9_-])/', $css);
	}
}

WP_CLI::add_command('apsm', 'APSM_CLI_Command');
