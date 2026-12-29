<?php

function sceneModelBindings(): void
{
    $app = app();
    $app->instance('concord', new class
    {
        public function model($contract)
        {
            return str_replace('\\Contracts\\', '\\Models\\', $contract);
        }

        public function getConvention()
        {
            return new class
            {
                public function modelForProxy($proxy)
                {
                    return substr($proxy, 0, -5);
                }

                public function contractForModel($model)
                {
                    return str_replace('\\Models\\', '\\Contracts\\', $model);
                }
            };
        }
    });
}
