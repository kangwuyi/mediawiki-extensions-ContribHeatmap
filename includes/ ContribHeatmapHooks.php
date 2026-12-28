<?php

namespace MediaWiki\Extension\ContribHeatmap;

use MediaWiki\MediaWikiServices;
use Parser;

class ContribHeatmapHooks {

	public static function onParserFirstCallInit( Parser $parser ) {
		$parser->setFunctionHook( 'contribheatmap', [ self::class, 'renderHeatmap' ] );
	}

	public static function renderHeatmap( Parser $parser, ...$args ) {
		$params = [
			'user' => '',
			'year' => (int)date( 'Y' ),
			'color' => '#2da44e',
			'bg' => '#ebedf0',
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
		$year = (int)$params['year'] ?: (int)date( 'Y' );
		$color = htmlspecialchars( $params['color'], ENT_QUOTES );
		$emptyBg = htmlspecialchars( $params['bg'], ENT_QUOTES );

		$services = MediaWikiServices::getInstance();
		$dbr = $services->getDBLoadBalancer()->getConnection( DB_REPLICA );

		$startTs = $dbr->timestamp( sprintf( '%04d0101000000', $year ) );
		$endTs = $dbr->timestamp( sprintf( '%04d1231235959', $year ) );

		$conds = [
			'rev_timestamp >= ' . $dbr->addQuotes( $startTs ),
			'rev_timestamp <= ' . $dbr->addQuotes( $endTs ),
		];
		$joins = [];

		// 如果指定了用户名，则关联 actor 表过滤；留空则统计全站所有贡献
		if ( $userName !== '' ) {
			$user = $services->getUserFactory()->newFromName( $userName );
			if ( !$user ) {
				return '<span class="error">Invalid user specified.</span>';
			}
			$joins['actor'] = [ 'JOIN', 'rev_actor = actor_id' ];
			$conds['actor_name'] = $user->getName();
		}

		$res = $dbr->select(
			[ 'revision', 'actor' ],
			[ 'rev_timestamp' ],
			$conds,
			__METHOD__,
			[],
			$joins
		);

		$counts = [];
		foreach ( $res as $row ) {
			// MediaWiki 时间戳格式为 YYYYMMDDHHMMSS
			$ts = $row->rev_timestamp;
			$dateKey = substr( $ts, 0, 4 ) . '-' . substr( $ts, 4, 2 ) . '-' . substr( $ts, 6, 2 );
			$counts[$dateKey] = ( $counts[$dateKey] ?? 0 ) + 1;
		}

		$svg = self::buildSvg( $year, $counts, $color, $emptyBg );

		return [ $svg, 'noparse' => true, 'isHTML' => true ];
	}

	private static function buildSvg( int $year, array $counts, string $color, string $emptyBg ): string {
		$cellSize = 11;
		$gap = 3;
		$step = $cellSize + $gap;

		$startTimestamp = gmmktime( 0, 0, 0, 1, 1, $year );
		$startDay = (int)gmdate( 'w', $startTimestamp );
		$isLeap = ( ( $year % 4 === 0 && $year % 100 !== 0 ) || ( $year % 400 === 0 ) );
		$totalDays = $isLeap ? 366 : 365;
		$cols = (int)ceil( ( $totalDays + $startDay ) / 7 );

		$width = $cols * $step;
		$height = 7 * $step;

		$html = '<div class="mw-contrib-heatmap" style="overflow-x:auto;">';
		$html .= sprintf(
			'<svg width="%d" height="%d" viewBox="0 0 %d %d" style="max-width:100%%;height:auto;display:block;">',
			$width, $height, $width, $height
		);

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
				'<rect x="%d" y="%d" width="%d" height="%d" rx="2" fill="%s" fill-opacity="%s"><title>%s: %d edits</title></rect>',
				$col * $step,
				$row * $step,
				$cellSize,
				$cellSize,
				$fill,
				$opacity,
				$dateStr,
				$c
			);
		}

		$html .= '</svg></div>';
		return $html;
	}
}
