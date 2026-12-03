<?php
declare(strict_types = 1);

final class bnum_pj extends bnum_plugin
{
    public $task = 'mail|settings';

    #[Override]
    public function init()
    {
        switch ($this->get_current_task()) {
            case 'mail':
                break;

            case 'settings':
                $this->init_settings();
                break;
            
            default:
                break;
        }
    }

    private function init_settings(): void {
        $HOOKS = [
            'preferences_list' => $this->hook_preferences_list(...),
            'preferences_save' => $this->hook_preferences_save(...)
        ];
                
        $this->add_hooks($HOOKS);
    }

    private function hook_preferences_list(array $args): array {
        return $args;
    }

    private function hook_preferences_save(array $args): array {
        return $args;
    }
}
