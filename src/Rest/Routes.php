<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Rest;

use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupException;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Application\Simulation\SimulationService;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\AmbiguousCommit;
use SabbirTechLabs\TradeMatrix\Infrastructure\Simulation\WooCatalog;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use Throwable;

final class Routes {
	public static function register(): void {
		$ruleService = new RuleService( Authorization::rules(...) );
		$settings = new SettingsService( Authorization::settings(...) );
		$rules = Authorization::rules(...);
		$manageSettings = Authorization::settings(...);
		$rulePath = '/rules/(?P<id>[1-9][0-9]{0,18})';

		self::route(
			'/rules',
			'GET',
			$rules,
			static function ( int $actor, WP_REST_Request $request ) use ( $ruleService ): array|WP_Error {
				$query = $request->get_query_params();
				$page = self::pageNumber( $query['page'] ?? '1' );
				$perPage = self::pageNumber( $query['per_page'] ?? '20' );
				$status = $query['status'] ?? null;
				$search = $query['search'] ?? null;
				if ( $page === null || $perPage === null || $perPage > 100
					|| array_diff( array_keys( $query ), [ 'page', 'per_page', 'status', 'search', 'rest_route', '_locale' ] ) !== []
					|| ( $status !== null && ! is_string( $status ) ) || ( $search !== null && ! is_string( $search ) ) ) {
					return self::invalid();
				}
				return $ruleService->list( $actor, $page, $perPage, $status, $search );
			}
		);
		self::route(
			$rulePath,
			'GET',
			$rules,
			static fn ( int $actor, WP_REST_Request $request ): array => $ruleService->get( $actor, self::ruleId( $request ) )
		);

		self::route(
			'/rules',
			'POST',
			$rules,
			static function ( int $actor, WP_REST_Request $request ) use ( $ruleService ): array|WP_Error {
				$body = self::body( $request, [ 'epoch', 'request_id', 'rule', 'expected_binding' ] );
				if ( ! is_array( $body ) || ! is_array( $body['rule'] ?? null ) || ! self::allowsBindingExpectation( $body ) ) {
					return self::invalid();
				}
				return $ruleService->create( $actor, $body['epoch'], $body['request_id'], $body['rule'], $body['expected_binding'] ?? null );
			}
		);

		self::route(
			$rulePath,
			'PATCH',
			$rules,
			static function ( int $actor, WP_REST_Request $request ) use ( $ruleService ): array|WP_Error {
				$body = self::body( $request, [ 'epoch', 'request_id', 'expected_version', 'rule', 'expected_binding' ] );
				if ( ! is_array( $body ) || ! is_array( $body['rule'] ?? null ) || ! is_string( $body['expected_version'] ?? null )
					|| ! self::allowsBindingExpectation( $body ) ) {
					return self::invalid();
				}
				return $ruleService->update( $actor, $body['epoch'], $body['request_id'], self::ruleId( $request ), $body['expected_version'], $body['rule'], $body['expected_binding'] ?? null );
			}
		);

		$actions = [
			'clone'   => $ruleService->cloneRule(...),
			'enable'  => $ruleService->enable(...),
			'disable' => $ruleService->disable(...),
			'archive' => $ruleService->archive(...),
		];
		foreach ( $actions as $name => $operation ) {
			self::route(
				$rulePath . '/' . $name,
				'POST',
				$rules,
				static function ( int $actor, WP_REST_Request $request ) use ( $name, $operation ): array|WP_Error {
					$keys = [ 'epoch', 'request_id', 'expected_version' ];
					if ( $name === 'clone' ) {
						$keys[] = 'label';
					}
					$body = self::body( $request, $keys );
					if ( ! is_array( $body ) || ! is_string( $body['expected_version'] ?? null )
						|| ( array_key_exists( 'label', $body ) && ! is_string( $body['label'] ) ) ) {
						return self::invalid();
					}
					$arguments = [ $actor, $body['epoch'], $body['request_id'], self::ruleId( $request ), $body['expected_version'] ];
					if ( $name === 'clone' ) {
						$arguments[] = $body['label'] ?? null;
					}
					return $operation( ...$arguments );
				}
			);
		}

		self::route( '/settings', 'GET', $manageSettings, $settings->get(...) );
		self::route(
			'/settings',
			'PATCH',
			$manageSettings,
			static function ( int $actor, WP_REST_Request $request ) use ( $settings ): array|WP_Error {
				$body = self::body( $request, [ 'epoch', 'request_id', 'expected_revision', 'settings' ] );
				if ( ! is_array( $body ) || ! is_array( $body['settings'] ?? null ) || ! is_string( $body['expected_revision'] ?? null ) ) {
					return self::invalid();
				}
				return $settings->update( $actor, $body['epoch'], $body['request_id'], $body['expected_revision'], $body['settings'] );
			}
		);

		$groups    = new GroupService();
		$simulator = new SimulationService( $ruleService, $groups, new WooCatalog() );
		self::route(
			'/simulate',
			'POST',
			$rules,
			static function ( int $actor, WP_REST_Request $request ) use ( $simulator ): array|WP_Error {
				$body = $request->get_json_params();
				if ( ! is_array( $body )
					|| array_diff( array_keys( $request->get_query_params() ), [ 'rest_route', '_locale', '_wpnonce' ] ) !== [] ) {
					return self::invalid();
				}
				return $simulator->evaluate( $actor, $body );
			}
		);

		$groupPath = '/customers/(?P<id>[1-9][0-9]{0,18})/group';
		$manageGroups = Authorization::groups(...);
		self::route(
			$groupPath,
			'GET',
			$manageGroups,
			static function ( int $actor, WP_REST_Request $request ) use ( $groups ): array|WP_Error {
				$id = self::userId( $request );
				return $id === null ? self::invalid() : $groups->get( $actor, $id );
			}
		);
		self::route(
			$groupPath,
			'PATCH',
			$manageGroups,
			static function ( int $actor, WP_REST_Request $request ) use ( $groups ): array|WP_Error {
				$id = self::userId( $request );
				$body = self::body( $request, [ 'epoch', 'request_id', 'membership_token', 'group' ] );
				if ( $id === null || ! is_array( $body ) || ! is_string( $body['membership_token'] ?? null ) || ! is_string( $body['group'] ?? null ) ) {
					return self::invalid();
				}
				return $groups->assign( $actor, $id, $body['epoch'], $body['request_id'], $body['membership_token'], $body['group'] );
			}
		);
	}

	private static function route( string $path, string $method, callable $permission, callable $action ): void {
		register_rest_route(
			'tradematrix/v1',
			$path,
			[
				'methods'             => $method,
				'permission_callback' => static function () use ( $permission ): bool|WP_Error {
					if ( $permission( get_current_user_id() ) ) {
						return true;
					}
					return new WP_Error(
						'tradematrix_forbidden',
						__( 'You cannot access this TradeMatrix resource.', 'tradematrix' ),
						[ 'status' => rest_authorization_required_code() ]
					);
				},
				'callback'            => static function ( WP_REST_Request $request ) use ( $action ): WP_Error|WP_REST_Response {
					try {
						$result = $action( get_current_user_id(), $request );
						if ( $result instanceof WP_Error ) {
							return $result;
						}
						$response = rest_ensure_response( $result );
						$response->header( 'Cache-Control', 'private, no-store' );
						return $response;
					} catch ( RuleException | GroupException $error ) {
						return new WP_Error( $error->errorCode, $error->getMessage(), [ 'status' => $error->httpStatus ] );
					} catch ( AmbiguousCommit $error ) {
						return new WP_Error( 'tradematrix_outcome_unknown', __( 'TradeMatrix could not confirm the outcome. Retry using the same request ID.', 'tradematrix' ), [ 'status' => 503 ] );
					} catch ( Throwable $error ) {
						return new WP_Error( 'tradematrix_unavailable', __( 'TradeMatrix storage is temporarily unavailable.', 'tradematrix' ), [ 'status' => 503 ] );
					}
				},
			]
		);
	}

	private static function allowsBindingExpectation( array $body ): bool {
		return ! array_key_exists( 'expected_binding', $body ) || is_array( $body['expected_binding'] );
	}

	private static function pageNumber( mixed $value ): ?int {
		if ( ! is_string( $value ) || preg_match( '/\A[1-9][0-9]{0,5}\z/', $value ) !== 1 ) {
			return null;
		}
		return (int) $value;
	}

	private static function ruleId( WP_REST_Request $request ): string {
		return $request->get_url_params()['id'];
	}

	private static function userId( WP_REST_Request $request ): ?int {
		try {
			return (int) RuleDefinition::positiveId( self::ruleId( $request ) );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	private static function body( WP_REST_Request $request, array $allowed ): ?array {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || array_diff( array_keys( $body ), $allowed ) !== []
			|| ! is_string( $body['epoch'] ?? null ) || ! is_string( $body['request_id'] ?? null ) ) {
			return null;
		}
		return $body;
	}

	private static function invalid(): WP_Error {
		return new WP_Error( 'tradematrix_invalid_request', __( 'Invalid TradeMatrix request.', 'tradematrix' ), [ 'status' => 400 ] );
	}
}
