<?php

namespace modules\hacmod\fields;
use Craft;
use yii\base\Module;
use craft\fields\MultiSelect;


class AnimalCategoriesMulti extends MultiSelect
{
    public function init(): void {
        $this->setAnimals();
		parent::init();
	}

	
	public static function displayName(): string {
		return "Animal Categories Multi";
	}

    protected function setAnimals(): void
    {
        $hacmod = Craft::$app->getModule('hacmod')->getInstance();
        
        $animals = $hacmod->getConfig()['animal_categories'];

        $this->options = [
            [
                'label' => 'Choose Category',
                'value' => '',
                'disabled' => true,
            ]
        ];

        foreach ($animals as $value) {

            $this->options[] = [
                'label' => $value,
                'value' => $value
            ];
        
        }
    }

    public function getSettingsHtml():?string
    {
        return "";
    }
}


?>