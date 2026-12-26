<?php

declare(strict_types=1);
namespace WikiBaseBridge;

/** A local page selector, not another copy of a Wikidata entity. */
final readonly class PageAssociation {
	public const PROPERTY_PREFIX = 'swsbase_wd_';
	public function __construct(public string $mode,public ?string $item=null,public ?string $site=null,public ?string $title=null) {}
	public static function isItem(mixed $id): bool {
		return is_string($id) && str_starts_with($id,'Q') && WikidataApiClient::isEntityId($id);
	}
	public static function explicit(string $id,string $title,string $automatic,string $site): ?self {
		$id=trim($id);$title=trim($title);
		if($id!==''){
			if(!self::isItem($id)){throw new \InvalidArgumentException('invalid-id');}
			return new self('id',$id);
		}
		if($title!==''){
			try{$title=WikidataApiClient::normalizeSitelink($site,$title);}catch(\InvalidArgumentException){throw new \InvalidArgumentException('invalid-title');}
			return new self('title',null,$site,$title);
		}
		return trim($automatic)==='0'?new self('off'):null;
	}
	public static function automatic(string $site,string $title): self {
		return new self('auto',null,$site,WikidataApiClient::normalizeSitelink($site,$title));
	}
	public function key(): ?array {
		return match($this->mode){'id'=>[$this->item],'title','auto'=>[$this->site,$this->title],default=>null};
	}
	public function encode(): string {return json_encode([$this->mode,$this->item,$this->site,$this->title],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
	/** Unique property per declared selector survives Parsoid fragment merging. */
	public function propertyName(): string {return self::PROPERTY_PREFIX.sha1($this->encode());}
	public static function fromProperties(array $properties): ?self {
		$selector=null;
		foreach($properties as $key=>$value){
			if(!str_starts_with((string)$key,self::PROPERTY_PREFIX)){continue;}
			$next=self::decode((string)$value);
			if($next===null||$key!==$next->propertyName()||($selector!==null&&$selector!=$next)){return new self('conflict');}
			$selector=$next;
		}
		return $selector;
	}

	public static function decode(?string $value): ?self {
		if($value===null||$value===''){return null;}
		$r=json_decode($value,true,512,JSON_THROW_ON_ERROR);
		if(!is_array($r)||count($r)!==4){throw new \UnexpectedValueException('Invalid page selector');}
		return match($r[0]){
			'id'=>self::explicit((string)$r[1],'','1','dewiki'),
			'title'=>self::explicit('',(string)$r[3],'1',(string)$r[2]),
			'off','conflict'=>new self($r[0]),
			default=>throw new \UnexpectedValueException('Invalid page selector mode')
		};
	}
}
