<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use MediaWiki\Parser\Parser;
use MediaWiki\Registration\ExtensionRegistry;

final class Hooks {
	public static function onLoadExtensionSchemaUpdates( \MediaWiki\Installer\DatabaseUpdater $updater ): void {
		$sql = dirname( __DIR__ ) . '/sql/' . $updater->getDB()->getType();
		foreach ( ['entity','sitelink','page','source'] as $name ) {
            $old='swsbase_wikidata_'.$name;$table='wbb_wikidata_'.$name;
            $db=$updater->getDB();
            if($db->tableExists($old,__METHOD__)){
                if($db->tableExists($table,__METHOD__)){throw new \RuntimeException('Both old and new Wikidata tables exist: '.$name.'; stop and inspect before migrating.');}
                $updater->addExtensionUpdate(['applyPatch',$sql.'/rename-'.$name.'.sql',true,'Renaming '.$old.' to '.$table]);
            }
            $updater->addExtensionTable($table,$sql.'/'.$table.'.sql');
        }
		$updater->addPostDatabaseUpdateMaintenance( MigrateWikidataCacheOnUpdate::class );
	}

	/** Secondary updates synchronize the selector; a changed selector queues one local reparse, never a Wikidata refresh. */
	public static function onLinksUpdateComplete( \MediaWiki\Deferred\LinksUpdate\LinksUpdate $update, $ticket ): void {
		PageAssociationService::create()->sync($update->getPageId(),$update->getRevisionRecord()?->getId(),true);
	}

	/** The actual saved revision, not a transcluded page or a refreshLinks run, triggers a job. */
	public static function onPageSaveComplete( $page, $user, $summary, $flags, $revision, $editResult ): void {
		$id=$page->getId();$rev=$revision->getId();
		\MediaWiki\Deferred\DeferredUpdates::addCallableUpdate(static function()use($id,$rev):void{
			PageAssociationService::create()->saved($id,$rev);
		});
	}
	public static function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ): void {
		PageAssociationService::create()->sync($pageid,null,true);
		if($redirid){PageAssociationService::create()->sync($redirid);}
	}
	public static function onPageDeleteComplete( $page, $deleter, $reason, $pageID, $deletedRev, $logEntry, $archivedRevisionCount ): void {
		\MediaWiki\Deferred\DeferredUpdates::addCallableUpdate(static function()use($pageID):void{PageAssociationService::create()->sync($pageID);});
	}

	public static function onExtensionTypes( array &$types ): void {
		$types['wikibase'] ??= wfMessage( 'wbb-version-group-wikibase' )->text();
	}

	public static function onScribuntoExternalLibraries( string $engine, array &$libraries ): bool {
		if ( $engine === 'lua' ) {
			$libraries['mw.wbb'] = WikidataLuaLibrary::class;
			if ( !ExtensionRegistry::getInstance()->isLoaded( 'WikibaseClient' ) ) {
				$libraries['mw.wikibase'] ??= WikibaseFallbackLuaLibrary::class;
			}
		}
		return true;
	}

	public static function onParserFirstCallInit( Parser $parser ): void {
		$parser->setFunctionHook( 'wbb_wikidata', [ WikidataRegistration::class, 'render' ] );
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'WikibaseClient' ) ) {
			$parser->setFunctionHook( 'wbb_wikidata_property', [ WikidataParserFunctions::class, 'property' ] );
			$parser->setFunctionHook( 'wbb_wikidata_statements', [ WikidataParserFunctions::class, 'statements' ] );
		}
	}

	public static function onGetDoubleUnderscoreIDs( array &$ids ): void {
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'WikibaseClient' ) ) {
			$ids[] = 'wbbExpectedUnconnectedPage';
		}
	}

	public static function onBeforePageDisplay( \MediaWiki\Output\OutputPage $out ): void {
		WikidataPagePresentation::languageLinks($out);
	}
}
