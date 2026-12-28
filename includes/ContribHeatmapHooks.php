<?php

use MediaWiki\MediaWikiServices;

class ContribHeatmapHooks {

	public static function onParserFirstCallInit( $parser ) {
		$parser->setFunctionHook( 'contribheatmap', [ self::class, 'renderHeatmap' ] );
	}

	public static function renderHeatmap( $parser, ...$args ) {
		$params = [
			'user' => '',
			'year' => 'auto',
			'color' => '#2da44e',
			'bg' => '#ebedf0',
			'text' => '#656d76',
			'axes' => '1',
			'legend' => '1',
		];

		foreach ( $args as $arg ) {
			$parts = explode( '=', $arg, 2 );
			if ( count( $parts ) === 2 ) {
				$key = strtolower( trim( $parts[0] ) );
				$val = trim( $parts[1] );
				if ( array_key_exists( $key, $params ) && $val !== '' ) {
					$params[$key] = $val;
				}
			}
		}

		$userName = $params['user'];
		$yearParam = strtolower( $params['year'] );
		$isRolling = ( $yearParam === 'auto' || !ctype_digit( $yearParam ) );
		$specificYear = $isRolling ? 0 : (int)$yearParam;

		$color = htmlspecialchars( $params['color'], ENT_QUOTES );
		$emptyBg = htmlspecialchars( $params['bg'], ENT_QUOTES );
		$textColor = htmlspecialchars( $params['text'], ENT_QUOTES );
		$showAxes = self::parseBool( $params['axes'] );
		$showLegend = self::parseBool( $params['legend'] );

		$services = MediaWikiServices::getInstance();

		// 校验用户名并标准化（确保缓存 Key 一致）
		$normalizedUser = '';
		if ( $userName !== '' ) {
			$user = $services->getUserFactory()->newFromName( $userName );
			if ( !$user ) {
				return [ '<span class="error">Invalid user: ' . htmlspecialchars( $userName ) . '</span>', 'isHTML' => true ];
			}
			$normalizedUser = $user->getName();
		}

		// 确定起止时间戳（UTC 零点对齐）
		if ( $isRolling ) {
			$todayStr = gmdate( 'Y-m-d' );
			$endTimestamp = gmmktime( 0, 0, 0, (int)gmdate( 'n' ), (int)gmdate( 'j' ), (int)gmdate( 'Y' ) );
			// 往前推 364 天，加上今天共 365 天（如果是闰年跨度则为 366 天）
			$startTimestamp = strtotime( '-1 year +1 day', $endTimestamp );
			$cacheDateScope = 'rolling_' . $todayStr;
		} else {
			$startTimestamp = gmmktime( 0, 0, 0, 1, 1, $specificYear );
			$endTimestamp = gmmktime( 0, 0, 0, 12, 31, $specificYear );
			$cacheDateScope = 'year_' . $specificYear;
		}

		// 使用 WANObjectCache（APCu）缓存查询结果 1 小时，防 purge 穿透
		$cache = $services->getMainWANObjectCache();
		$cacheKey = $cache->makeKey(
			'contribheatmap',
			$normalizedUser === '' ? 'all' : md5( $normalizedUser ),
			$cacheDateScope
		);

		$stats = $cache->getWithSetCallback(
			$cacheKey,
			$cache::TTL_HOUR,
			function () use ( $services, $normalizedUser, $startTimestamp, $endTimestamp ) {
				$dbr = $services->getDBLoadBalancer()->getConnection( DB_REPLICA );

				$startTs = $dbr->timestamp( gmdate( 'Ymd', $startTimestamp ) . '000000' );
				$endTs = $dbr->timestamp( gmdate( 'Ymd', $endTimestamp ) . '235959' );

				$tables = [ 'revision' ];
				$conds = [
					'rev_timestamp >= ' . $dbr->addQuotes( $startTs ),
					'rev_timestamp <= ' . $dbr->addQuotes( $endTs ),
				];
				$joins = [];

				if ( $normalizedUser !== '' ) {
					$tables[] = 'actor';
					$joins['actor'] = [ 'JOIN', 'rev_actor = actor_id' ];
					$conds['actor_name'] = $normalizedUser;
				}

				$res = $dbr->select(
					$tables,
					[
						'day' => 'LEFT(rev_timestamp, 8)',
						'cnt' => 'COUNT(*)',
					],
					$conds,
					__METHOD__,
					[ 'GROUP BY' => 'LEFT(rev_timestamp, 8)' ],
					$joins
				);

				$counts = [];
				$totalEdits = 0;
				foreach ( $res as $row ) {
					$d = (string)$row->day;
					$dateKey = substr( $d, 0, 4 ) . '-' . substr( $d, 4, 2 ) . '-' . substr( $d, 6, 2 );
					$c = (int)$row->cnt;
					$counts[$dateKey] = $c;
					$totalEdits += $c;
				}

				return [
					'counts' => $counts,
					'total' => $totalEdits,
				];
			}
		);

		$summaryLabel = $isRolling
			? sprintf( '过去一年共 %d 次编辑', $stats['total'] )
			: sprintf( '%d 年共 %d 次编辑', $specificYear, $stats['total'] );

		$svg = self::buildSvg(
			$startTimestamp,
			$endTimestamp,
			$stats['counts'],
			$summaryLabel,
			$color,
			$emptyBg,
			$textColor,
			$showAxes,
			$showLegend
		);

		return [ $svg, 'noparse' => true, 'isHTML' => true ];
	}

	private static function parseBool( string $val ): bool {
		$v = strtolower( trim( $val ) );
		return !in_array( $v, [ '0', 'false', 'no', 'off' ], true );
	}

	private static function buildSvg(
		int $startTimestamp,
		int $endTimestamp,
		array $counts,
		string $summaryLabel,
		string $color,
		string $emptyBg,
		string $textColor,
		bool $showAxes,
		bool $showLegend
	): string {
		$cellSize = 11;
		$gap = 3;
		$step = $cellSize + $gap;

		$offsetX = $showAxes ? 30 : 0;
		$offsetY = $showAxes ? 18 : 0;
		$legendHeight = $showLegend ? 24 : 0;

		$startDay = (int)gmdate( 'w', $startTimestamp );
		$totalDays = (int)round( ( $endTimestamp - $startTimestamp ) / 86400 ) + 1;
		$cols = (int)ceil( ( $totalDays + $startDay ) / 7 );

		$gridWidth = $cols * $step - $gap;
		$gridHeight = 7 * $step - $gap;

		$width = $offsetX + $gridWidth + 2;
		$height = $offsetY + $gridHeight + $legendHeight + 2;

		$fontStyle = 'font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Helvetica,Arial,sans-serif;font-size:10px;';

		$html = '<div class="mw-contrib-heatmap" style="overflow-x:auto;margin:8px 0;">';
		$html .= sprintf(
			'<svg width="%d" height="%d" viewBox="0 0 %d %d" style="min-width:%dpx;height:%dpx;display:block;">',
			$width, $height, $width, $height, $width, $height
		);

		// 1. 可选：顶部月份与左侧星期坐标轴
		if ( $showAxes ) {
			$monthNames = [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];
			$lastMonth = -1;
			$lastLabelCol = -4;

			for ( $i = 0; $i < $totalDays; $i++ ) {
				$dayTs = $startTimestamp + ( $i * 86400 );
				$m = (int)gmdate( 'n', $dayTs ) - 1;
				$col = (int)floor( ( $i + $startDay ) / 7 );

				if ( $m !== $lastMonth ) {
					// 确保相邻月份标签至少间隔 3 列，防止首尾月份文字重叠
					if ( $col - $lastLabelCol >= 3 ) {
						$html .= sprintf(
							'<text x="%d" y="11" fill="%s" style="%s">%s</text>',
							$offsetX + $col * $step,
							$textColor,
							$fontStyle,
							$monthNames[$m]
						);
						$lastLabelCol = $col;
					}
					$lastMonth = $m;
				}
			}

			$weekLabels = [ 1 => 'Mon', 3 => 'Wed', 5 => 'Fri' ];
			foreach ( $weekLabels as $rowIdx => $label ) {
				$html .= sprintf(
					'<text x="0" y="%d" fill="%s" style="%s">%s</text>',
					$offsetY + $rowIdx * $step + 9,
					$textColor,
					$fontStyle,
					$label
				);
			}
		}

		// 2. 渲染主网格
		for ( $i = 0; $i < $totalDays; $i++ ) {
			$dayTs = $startTimestamp + ( $i * 86400 );
			$dateStr = gmdate( 'Y-m-d', $dayTs );
			$c = $counts[$dateStr] ?? 0;

			$col = (int)floor( ( $i + $startDay ) / 7 );
			$row = (int)gmdate( 'w', $dayTs );

			if ( $c === 0 ) {
				$fill = $emptyBg;
				$opacity = '1';
			} elseif ( $c === 1 ) {
				$fill = $color;
				$opacity = '0.35';
			} elseif ( $c <= 3 ) {
				$fill = $color;
				$opacity = '0.6';
			} elseif ( $c <= 6 ) {
				$fill = $color;
				$opacity = '0.8';
			} else {
				$fill = $color;
				$opacity = '1';
			}

			$html .= sprintf(
				'<rect x="%d" y="%d" width="%d" height="%d" rx="2" fill="%s" fill-opacity="%s"><title>%s: %d 次编辑</title></rect>',
				$offsetX + $col * $step,
				$offsetY + $row * $step,
				$cellSize,
				$cellSize,
				$fill,
				$opacity,
				$dateStr,
				$c
			);
		}

		// 3. 可选：底部统计文案与图例
		if ( $showLegend ) {
			$footerY = $offsetY + $gridHeight + 17;
			$html .= sprintf(
				'<text x="%d" y="%d" fill="%s" style="%s">%s</text>',
				$offsetX,
				$footerY,
				$textColor,
				$fontStyle,
				htmlspecialchars( $summaryLabel, ENT_QUOTES )
			);

			$rightEdge = $offsetX + $gridWidth;
			$moreWidth = 28;
			$lessWidth = 26;
			$boxesWidth = 5 * $cellSize + 4 * $gap;
			$legendStartX = $rightEdge - $moreWidth - $boxesWidth - $lessWidth - 8;

			$html .= sprintf(
				'<text x="%d" y="%d" fill="%s" style="%s">Less</text>',
				$legendStartX,
				$footerY,
				$textColor,
				$fontStyle
			);

			$levels = [
				[ $emptyBg, '1' ],
				[ $color, '0.35' ],
				[ $color, '0.6' ],
				[ $color, '0.8' ],
				[ $color, '1' ],
			];

			$boxStartX = $legendStartX + $lessWidth + 4;
			$boxY = $footerY - 9;
			foreach ( $levels as $idx => $lvl ) {
				$html .= sprintf(
					'<rect x="%d" y="%d" width="%d" height="%d" rx="2" fill="%s" fill-opacity="%s" />',
					$boxStartX + $idx * $step,
					$boxY,
					$cellSize,
					$cellSize,
					$lvl[0],
					$lvl[1]
				);
			}

			$html .= sprintf(
				'<text x="%d" y="%d" fill="%s" style="%s">More</text>',
				$boxStartX + $boxesWidth + 4,
				$footerY,
				$textColor,
				$fontStyle
			);
		}

		$html .= '</svg></div>';
		return $html;
	}
}
