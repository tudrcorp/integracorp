<?php

declare(strict_types=1);

it('la ficha de la orden de servicio muestra referencia, caso enlazado, paciente y cédula sobre las pestañas', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Filament/Operations/Resources/OperationServiceOrders/Schemas/OperationServiceOrderInfolist.php');

    expect($source)
        ->toContain("TextEntry::make('header_reference_number')")
        ->toContain("TextEntry::make('header_case_code')")
        ->toContain("TextEntry::make('header_patient_name')")
        ->toContain("TextEntry::make('header_patient_identification')")
        ->toContain("TelemedicineCaseResource::getUrl('view', ['record' => \$case->getKey()])")
        ->toContain('TelemedicineCaseResource::canViewAny()')
        ->and(strpos($source, 'self::identityHeader(),'))->toBeLessThan(strpos($source, "Tabs::make('operationServiceOrderInfolistTabs')"));
});
