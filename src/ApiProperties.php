<?php
declare(strict_types=1);
namespace WikiBaseBridge;
use MediaWiki\Api\ApiBase;

final class ApiProperties extends ApiBase {
    public function execute(): void {
        $this->getMain()->setCacheMode('private');
        try {
            $data=PropertyLookup::lookup($this->getContext(),$this->extractRequestParams());
            $this->getResult()->addValue(null,$this->getModuleName(),$data);
        } catch(\InvalidArgumentException $e){$this->dieWithError('wbb-property-invalid','invalidinput');}
        catch(\Throwable $e){$this->dieWithError('wbb-property-unavailable','unavailable');}
    }
    public function getAllowedParams(): array {return PropertyLookup::allowedParams($this->getLanguage()->getCode());}
    public function isWriteMode(): bool {return false;}
}
