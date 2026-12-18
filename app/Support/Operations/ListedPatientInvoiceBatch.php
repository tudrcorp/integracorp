<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicineCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Emite las facturas a pacientes de un lote cerrado de órdenes de medicamentos.
 *
 * Cada orden ya tiene una cotización APROBADA de lo no cubierto, pero se aprobó
 * sin marcar «genera factura». La factura sale por el mismo emisor que al aprobar
 * una cotización: a nombre del paciente, con el total de venta de la cotización
 * (costo más el % de utilidad) y el N.º de siniestro del caso.
 *
 * No toca el estatus de la orden. Si la orden está caducada, la factura igual se
 * emite: el compromiso ya estaba cotizado y aprobado.
 */
final class ListedPatientInvoiceBatch
{
    public const ACTION_ISSUE = 'emitir';

    public const ACTION_SKIP = 'omitir';

    public const ACTION_ALREADY = 'ya_emitida';

    /** Diferencia aceptable entre la suma de líneas y el total guardado de la cotización. */
    public const TOTAL_TOLERANCE_USD = 0.05;

    private const MINIMUM_NAME_SCORE = 2;

    /**
     * Orden, N.º de siniestro y nombre tal como los entregó Operaciones.
     *
     * @return list<array{order: string, claim: string, name: string}>
     */
    public static function rows(): array
    {
        return [
            ['order' => 'ORD-0650', 'claim' => '3150510420906', 'name' => 'DISNEY JACKELINE MILLAMIZAR'],
            ['order' => 'ORD-0671', 'claim' => '3150510419812', 'name' => 'ANGEL CUSTODIO ARAUJO'],
            ['order' => 'ORD-0693', 'claim' => '3150510421145', 'name' => 'MARIA DEL CARMEN BARRETO'],
            ['order' => 'ORD-0717', 'claim' => '3150510423246', 'name' => 'MIRANDA SALOME RAMIREZ MARIN'],
            ['order' => 'ORD-0768', 'claim' => '3150510423624', 'name' => 'LORIANNY FABIOLA ALVAREZ ARAUJO'],
            ['order' => 'ORD-0783', 'claim' => '3150510424462', 'name' => 'CASTILLO LINDOMAR'],
            ['order' => 'ORD-0814', 'claim' => '3150510424008', 'name' => 'DAIROLI TORCATE'],
            ['order' => 'ORD-0897', 'claim' => '3150510424502', 'name' => 'ARAUJO SUAREZ RAMON ANTONIO'],
            ['order' => 'ORD-0961', 'claim' => '3150510423245', 'name' => 'LEAL CATARI BRENDA GISELE'],
            ['order' => 'ORD-0689', 'claim' => '3150510421157', 'name' => 'YUDITH CARRUCI'],
            ['order' => 'ORD-0691', 'claim' => '3150510421160', 'name' => 'LESLIE MOSQUERA'],
            ['order' => 'ORD-0726', 'claim' => '3150510423267', 'name' => 'TEOFILO GUTIERREZ'],
            ['order' => 'ORD-0601', 'claim' => '3150510419591', 'name' => 'BRYANNY PAOLA SALAS PEREZ'],
            ['order' => 'ORD-0602', 'claim' => '3150510423370', 'name' => 'THOMAS JESUS GUTIERREZ ROJAS'],
            ['order' => 'ORD-0603', 'claim' => '3150510419784', 'name' => 'DIAN IRWIN BASTIDAS AGUILAR'],
            ['order' => 'ORD-0604', 'claim' => '3150510419782', 'name' => 'JESUS DAVID BRICEÑO TOVAR'],
            ['order' => 'ORD-0607', 'claim' => '3150510419785', 'name' => 'NOHEMI MARGARITA MONTILLA DE PINEDA'],
            ['order' => 'ORD-0609', 'claim' => '3150510422215', 'name' => 'FULCADO ARRIAS ASNALDO JESUS'],
            ['order' => 'ORD-0610', 'claim' => '3150510420824', 'name' => 'MARIA VICTORIA NELO DE ROJAS'],
            ['order' => 'ORD-0612', 'claim' => '3150510423391', 'name' => 'YANETH DEL VALLE BENITEZ MAS'],
            ['order' => 'ORD-0614', 'claim' => '3150510423376', 'name' => 'ISAIAS DAVID VILLASMIL GRATEROL'],
            ['order' => 'ORD-0615', 'claim' => '3150510420894', 'name' => 'OSMAR YFRAIN PACHECO'],
            ['order' => 'ORD-0620', 'claim' => '3150510419799', 'name' => 'YASMINA DEL ROSARIO BRICEÑO BAPTISTA'],
            ['order' => 'ORD-0621', 'claim' => '3150510419804', 'name' => 'MARIA CONCEPCION HERNANDEZ AZUAJE'],
            ['order' => 'ORD-0622', 'claim' => '3150510420847', 'name' => 'ALEJANDRA GABRIELA HERNANDEZ CHIRINOS'],
            ['order' => 'ORD-0625', 'claim' => '3150510419797', 'name' => 'ALBANNY VICTORIA ROJAS NELO'],
            ['order' => 'ORD-0639', 'claim' => '3150510421156', 'name' => 'JANIMAR CHIQUINQUIRA FIGUEROA GRATEROL'],
            ['order' => 'ORD-0642', 'claim' => '3150510422180', 'name' => 'JOSE ALBERTO HEATH VILORIA'],
            ['order' => 'ORD-0643', 'claim' => '3150510420663', 'name' => 'LEONOR DEL VALLE AIZPURUA'],
            ['order' => 'ORD-0644', 'claim' => '3150510422182', 'name' => 'DARIANNYS SARAY FERNANDEZ'],
            ['order' => 'ORD-0647', 'claim' => '3150510423383', 'name' => 'JOSE ALBERTO HEATH VILORIA'],
            ['order' => 'ORD-0648', 'claim' => '3150510422198', 'name' => 'MARIA CONSUELO MORILLO DE GOMEZ'],
            ['order' => 'ORD-0649', 'claim' => '3150510420900', 'name' => 'MIGDALIA JOSEFINA GOMEZ MORILLO'],
            ['order' => 'ORD-0651', 'claim' => '3150510423419', 'name' => 'YOSEGLY COROMOTO PICHARDO NAVA'],
            ['order' => 'ORD-0655', 'claim' => '3150510420840', 'name' => 'JENNY DEL CARMEN VARGAS ANDRADE'],
            ['order' => 'ORD-0657', 'claim' => '3150510422219', 'name' => 'JERFERSON JOSE VALERA BRAVO'],
            ['order' => 'ORD-0658', 'claim' => '3150510422218', 'name' => 'CAROLAY ANDREINA VALERA BRAVO'],
            ['order' => 'ORD-0660', 'claim' => '3150510422199', 'name' => 'LEONARD RUIZ'],
            ['order' => 'ORD-0661', 'claim' => '3150510423230', 'name' => 'RUIZ LEONARD'],
            ['order' => 'ORD-0662', 'claim' => '3150510419809', 'name' => 'SARA CRISNEY ROJAS ALCANTARA'],
            ['order' => 'ORD-0663', 'claim' => '3150510423269', 'name' => 'LEANDRO SALAZAR'],
            ['order' => 'ORD-0664', 'claim' => '3150510419610', 'name' => 'ELOISA ALVAREZ HERNANDEZ'],
            ['order' => 'ORD-0665', 'claim' => '3150510421154', 'name' => 'MARY ROJAS'],
            ['order' => 'ORD-0668', 'claim' => '3150510421159', 'name' => 'NORBERTO OROZCO'],
            ['order' => 'ORD-0670', 'claim' => '3150510419806', 'name' => 'XIOREMAR MARGARITA PEREZ'],
            ['order' => 'ORD-0671', 'claim' => '3150510423299', 'name' => 'EVERT LENIN CARRASCO GONZALEZ'],
            ['order' => 'ORD-0674', 'claim' => '3150510422214', 'name' => 'NATALIA VALENTINA MONTILLA CARRILLO'],
            ['order' => 'ORD-0679', 'claim' => '3150510423324', 'name' => 'XIOREMAR MARGARITA PEREZ'],
            ['order' => 'ORD-0681', 'claim' => '3150510421152', 'name' => 'ALEXIS JOSE SAAVEDRA GIL'],
            ['order' => 'ORD-0682', 'claim' => '3150510423367', 'name' => 'MARIA BENITA GIL'],
            ['order' => 'ORD-0683', 'claim' => '3150510421145', 'name' => 'MARIA DEL CARMEN BARRETO'],
            ['order' => 'ORD-0686', 'claim' => '3150510422183', 'name' => 'HANDRY THAIS CASTILLO'],
            ['order' => 'ORD-0687', 'claim' => '3150510423282', 'name' => 'EDGAR LOPEZ'],
            ['order' => 'ORD-0688', 'claim' => '3150510423278', 'name' => 'EDGAR LOPEZ'],
            ['order' => 'ORD-0695', 'claim' => '3150510422213', 'name' => 'VERONIKA BRICENO'],
            ['order' => 'ORD-0709', 'claim' => '3150510422194', 'name' => 'FRANCISCO BARROETA'],
            ['order' => 'ORD-0710', 'claim' => '3150510422185', 'name' => 'DAVID ROMERO ALDANA'],
            ['order' => 'ORD-0712', 'claim' => '3150510423507', 'name' => 'RENATO ANTONIO LEON HERNANDEZ'],
            ['order' => 'ORD-0713', 'claim' => '3150510422212', 'name' => 'YADIRA DEL CARMEN MARQUINA'],
            ['order' => 'ORD-0714', 'claim' => '3150510423428', 'name' => 'YASMINA DEL ROSARIO BRICENO'],
            ['order' => 'ORD-0715', 'claim' => '3150510422197', 'name' => 'YULEXI DE CARMEN BENITEZ'],
            ['order' => 'ORD-0718', 'claim' => '3150510423248', 'name' => 'GLADYS LUCIA SALCEDO GRATEROL'],
            ['order' => 'ORD-0719', 'claim' => '3150510423342', 'name' => 'VILCHEZ OLIVARES ALBERTO'],
            ['order' => 'ORD-0720', 'claim' => '3150510423272', 'name' => 'CARRASCO GONZALEZ EVERT'],
            ['order' => 'ORD-0722', 'claim' => '3150510423413', 'name' => 'MARLENI RAFAELA SUAREZ DE MAVAREZ'],
            ['order' => 'ORD-0724', 'claim' => '3150510422220', 'name' => 'ROXANNA DURAN DE VILORIA'],
            ['order' => 'ORD-0728', 'claim' => '3150510423345', 'name' => 'GLEDYS COBARRUBIA DE MEDINA'],
            ['order' => 'ORD-0729', 'claim' => '3150510423529', 'name' => 'ELIDA ROSA REYES AZUAJE'],
            ['order' => 'ORD-0731', 'claim' => '3150510423388', 'name' => 'YANETH DEL VALLE BENITEZ MAS'],
            ['order' => 'ORD-0732', 'claim' => '3150510423416', 'name' => 'ELIDE PAOLA PEÑA MELENDEZ'],
            ['order' => 'ORD-0733', 'claim' => '3150510423458', 'name' => 'MOSQUERA ANGEL ANTONIO'],
            ['order' => 'ORD-0734', 'claim' => '3150510423407', 'name' => 'SANCHEZ CLAVIJO JUAN BAUTISTA'],
            ['order' => 'ORD-0738', 'claim' => '3150510422216', 'name' => 'ANYELICA DEL CARMEN ACURERO MONTILLA'],
            ['order' => 'ORD-0739', 'claim' => '3150510423380', 'name' => 'ONESIMO SANTIAGO AZUAJE QUINTER'],
            ['order' => 'ORD-0741', 'claim' => '315051042345', 'name' => 'JHONNY BRAVO OQUENDO'],
            ['order' => 'ORD-0743', 'claim' => '3150510423494', 'name' => 'CRISTAL ALEJANDRA SALAS ACOSTA'],
            ['order' => 'ORD-0744', 'claim' => '3150510419796', 'name' => 'ASNALDO JESUS FULCADO ARRIAS'],
            ['order' => 'ORD-0744', 'claim' => '3150510423396', 'name' => 'ASNALDO JESUS FULCADO ARRIAS'],
            ['order' => 'ORD-0745', 'claim' => '3150510423491', 'name' => 'CARMELA VICTORIA'],
            ['order' => 'ORD-0748', 'claim' => '3150510423618', 'name' => 'LUIS GABRIEL ABREU'],
            ['order' => 'ORD-0749', 'claim' => '3150510423622', 'name' => 'LUIS GABRIEL ABREU'],
            ['order' => 'ORD-0751', 'claim' => '3150510423619', 'name' => 'AHENOBARDO FUENMAYOR'],
            ['order' => 'ORD-0752', 'claim' => '3150510423605', 'name' => 'JOSE ROA'],
            ['order' => 'ORD-0753', 'claim' => '3150510423627', 'name' => 'JOSE ROA'],
            ['order' => 'ORD-0755', 'claim' => '3150510423429', 'name' => 'NESTOR RAMON FANEITE CHIRINO'],
            ['order' => 'ORD-0761', 'claim' => '3150510423337', 'name' => 'NOHEMI MONTILLA DE PINEDA'],
            ['order' => 'ORD-0763', 'claim' => '3150510423734', 'name' => 'SALAS MONTILLA PABLO EMIGDIO'],
            ['order' => 'ORD-0764', 'claim' => '3150510423734', 'name' => 'SALAS MONTILLA PABLO EMIGDIO'],
            ['order' => 'ORD-0774', 'claim' => '3150510423765', 'name' => 'THAIRELIS CECILIA GRATEROL'],
            ['order' => 'ORD-0778', 'claim' => '3150510423634', 'name' => 'BRICENO MARQUEZ VERONIKA ANDRE'],
            ['order' => 'ORD-0779', 'claim' => '3150510423629', 'name' => 'IGNACIA DEL CARMEN DUARTE VILLA'],
            ['order' => 'ORD-0780', 'claim' => '3150510423509', 'name' => 'ROJAS DE GUTIERREZ ZULIMEY BEA'],
            ['order' => 'ORD-0781', 'claim' => '3150510423840', 'name' => 'EVELYS BELLADORA MORALES GOMEZ'],
            ['order' => 'ORD-0784', 'claim' => '3150510423410', 'name' => 'SORELY DEL VALLE GODOY PENA'],
            ['order' => 'ORD-0785', 'claim' => '3150510423914', 'name' => 'LIA VALENTINA DE ISABELLA TORREALBA'],
            ['order' => 'ORD-0789', 'claim' => '3150510423918', 'name' => 'MARIA CELSA CASTELLANO'],
            ['order' => 'ORD-0790', 'claim' => '3150510424011', 'name' => 'ARSENIO PINTO'],
            ['order' => 'ORD-0791', 'claim' => '3150510423969', 'name' => 'JOSE FELIX CALDERA CASTELLANO'],
            ['order' => 'ORD-0791', 'claim' => '3150510424469', 'name' => 'JOSE FELIX CALDERA CASTELLANOS'],
            ['order' => 'ORD-0792', 'claim' => '3150510423626', 'name' => 'GAEL JOSE MOSQUERA GARCIA'],
            ['order' => 'ORD-0800', 'claim' => '3150510420660', 'name' => 'JARIELYS ESTHER GIL CASTRO'],
            ['order' => 'ORD-0801', 'claim' => '3150510423724', 'name' => 'ZULEYDI ZULIMAR QUINTERO'],
            ['order' => 'ORD-0806', 'claim' => '3150510424478', 'name' => 'TORO PICHARDO YOANDRI JOSE'],
            ['order' => 'ORD-0807', 'claim' => '3150510424474', 'name' => 'JOSE ANTONIO ORTIZ GONZALEZ'],
            ['order' => 'ORD-0808', 'claim' => '3150510424472', 'name' => 'ADRIANNY CAROLINA MONTES RIVAS'],
            ['order' => 'ORD-0809', 'claim' => '3150510423945', 'name' => 'DISNEY JACKELINE MILLAMIZAR'],
            ['order' => 'ORD-0810', 'claim' => '3150510420642', 'name' => 'VALERIA ANDREINA ROA'],
            ['order' => 'ORD-0811', 'claim' => '3150510423630', 'name' => 'YUSNELLY DEL CARMEN HERNANDEZ'],
            ['order' => 'ORD-0813', 'claim' => '3150510420633', 'name' => 'HANDRY THAIS CASTILLO CARUCI'],
            ['order' => 'ORD-0815', 'claim' => '3150510420641', 'name' => 'JULIO ENRIQUE TERAN'],
            ['order' => 'ORD-0817', 'claim' => '3150510424465', 'name' => 'MARIA VICTORIA URDANETA ROJAS'],
            ['order' => 'ORD-0818', 'claim' => '3150510420652', 'name' => 'EMMA MOSQUERA'],
            ['order' => 'ORD-0820', 'claim' => '3150510424464', 'name' => 'HERRERA CORONEL JOSE'],
            ['order' => 'ORD-0823', 'claim' => '3150510424480', 'name' => 'RODRIGUEZ TRIBINO ALBA MELISSA'],
            ['order' => 'ORD-0826', 'claim' => '3150510423996', 'name' => 'JOSE FELIX CALDERA CASTELLANOS'],
            ['order' => 'ORD-0827', 'claim' => '3150510420657', 'name' => 'JUAN MEDINA'],
            ['order' => 'ORD-0829', 'claim' => '3150510423379', 'name' => 'LORENY CANELON'],
            ['order' => 'ORD-0829', 'claim' => '3150510424501', 'name' => 'LORENY DEL ROSARIO CANELON VIELMA'],
            ['order' => 'ORD-0831', 'claim' => '3150510424505', 'name' => 'ASAIR SALAZAR'],
            ['order' => 'ORD-0832', 'claim' => '3150510424514', 'name' => 'MARIA ISABEL MONTES DE OCA'],
            ['order' => 'ORD-0834', 'claim' => '3150510424511', 'name' => 'ILVERT IGNACIO GARCIA PEREZ'],
            ['order' => 'ORD-0835', 'claim' => '3150510424517', 'name' => 'OLGA YNES VASQUEZ SAAVEDRA'],
            ['order' => 'ORD-0836', 'claim' => '3150510424510', 'name' => 'DEREX MATHIAS FUENMAYOR MONTILLA'],
            ['order' => 'ORD-0837', 'claim' => '3150510424515', 'name' => 'MENDEZ QUINTERO CARLOS EDUARDO'],
            ['order' => 'ORD-0838', 'claim' => '3150510424504', 'name' => 'FRANCISCO JAVIER GIL CASTRO'],
            ['order' => 'ORD-0839', 'claim' => '3150510424506', 'name' => 'MACHADO OCHOA TOMAS GREGORIO'],
            ['order' => 'ORD-0840', 'claim' => '3150510424518', 'name' => 'MACHADO OCHOA TOMAS GREGORIO'],
            ['order' => 'ORD-0841', 'claim' => '3150510424492', 'name' => 'MARIA ANDREINA VICUNA APARICIO'],
            ['order' => 'ORD-0842', 'claim' => '3150510424500', 'name' => 'EMMA DENISSE MACHADO VICUÑA'],
            ['order' => 'ORD-0843', 'claim' => '3150510424499', 'name' => 'TERESA DE JESUS OHOA JIMENEZ'],
            ['order' => 'ORD-0844', 'claim' => '3150510424512', 'name' => 'ELSA JOSEFINA SANCHEZ DE MATOS'],
            ['order' => 'ORD-0846', 'claim' => '3150510424498', 'name' => 'ADRIANNY CAROLINA MONTES RIVAS'],
            ['order' => 'ORD-0847', 'claim' => '3150510424509', 'name' => 'PINTO CEDENO ARSENIO'],
            ['order' => 'ORD-0848', 'claim' => '3150510424493', 'name' => 'ARIADNA SOFIA RUIZ VILLASMIL'],
            ['order' => 'ORD-0849', 'claim' => '3150510424494', 'name' => 'SALAZAR MARTINEZ LEANDRO ARTURO'],
            ['order' => 'ORD-0850', 'claim' => '3150510424488', 'name' => 'ITALO ANTONIO GARCIA DURAN'],
            ['order' => 'ORD-0851', 'claim' => '3150510424487', 'name' => 'IVONNE MARGARITA BRICENO PERDOMO'],
            ['order' => 'ORD-0852', 'claim' => '3150510420635', 'name' => 'JOSE GREGORIO BRICEÑO SUAREZ'],
            ['order' => 'ORD-0853', 'claim' => '3150510424483', 'name' => 'MARIA JOSE CARIDAD DABOIN'],
            ['order' => 'ORD-0858', 'claim' => '3150510424484', 'name' => 'VALERIE STEPHANY PRIETO GOMEZ'],
            ['order' => 'ORD-0863', 'claim' => '3150510420634', 'name' => 'GILBERTO RIVAS'],
            ['order' => 'ORD-0865', 'claim' => '3150510424491', 'name' => 'NIXIMAR ALEJANDRA FRIAS PEREZ'],
            ['order' => 'ORD-0866', 'claim' => '315051042448', 'name' => 'NALANY NAZARET FRIAS PEREZ'],
            ['order' => 'ORD-0895', 'claim' => '3150510420643', 'name' => 'EDDY ROJAS'],
            ['order' => 'ORD-0922', 'claim' => '3150510424013', 'name' => 'MAVAREZ YOUJAN JOSE'],
            ['order' => 'ORD-0964', 'claim' => '3150510423990', 'name' => 'JOSE LUIS CALDERA'],
            ['order' => 'ORD-0967', 'claim' => '3150510423363', 'name' => 'ALEXIS GREGORIO GARCIA'],
            ['order' => 'ORD-0969', 'claim' => '3150510311532', 'name' => 'DOMINGUEZ GUTIERREZ MIGUEL'],
            ['order' => 'ORD-0971', 'claim' => '3150510423312', 'name' => 'ROSA ELENA GUTIERREZ DE DOMINGUEZ'],
            ['order' => 'ORD-0972', 'claim' => '3150510423309', 'name' => 'GRACIELA MARIA CAMACHO DE PEREZ'],
            ['order' => 'ORD-0973', 'claim' => '3150510423335', 'name' => 'URDANETA TERAN JORMAN DAVID'],
            ['order' => 'ORD-0974', 'claim' => '3150510423346', 'name' => 'JOSE GREGORIO BRICEÑO SUAREZ'],
            ['order' => 'ORD-0975', 'claim' => '3150510423451', 'name' => 'ASAIR SALAZAR'],
            ['order' => 'ORD-0979', 'claim' => '3150510423384', 'name' => 'YOSEGLY COROMOTO PICHARDO NAVA'],
            ['order' => 'ORD-0980', 'claim' => '3150510423525', 'name' => 'ZULAY MARGARITA FLORES NIEVES'],
            ['order' => 'ORD-0983', 'claim' => '3150510423499', 'name' => 'NELY DEL CARMEN CARUCI'],
            ['order' => 'ORD-0986', 'claim' => '3150510423504', 'name' => 'JHONNY BRAVO OQUENDO'],
            ['order' => 'ORD-0993', 'claim' => '3150510423520', 'name' => 'MENDEZ QUINTERO CARLOS EDUARDO'],
            ['order' => 'ORD-0994', 'claim' => '3150510423518', 'name' => 'THAIRELIS CECILIA GRATEROL DE LOZZADA'],
            ['order' => 'ORD-0995', 'claim' => '3150510423535', 'name' => 'JOSIAS ALVAREZ TORCATE'],
            ['order' => 'ORD-0999', 'claim' => '3150510423526', 'name' => 'CHACON HERNANDEZ JIMMY ARNOLDO'],
            ['order' => 'ORD-1001', 'claim' => '3150510423524', 'name' => 'MARIANYELIS KARINA VASQUEZ VASQUEZ'],
            ['order' => 'ORD-1002', 'claim' => '3150510423521', 'name' => 'BELKYS COROMOTO GONZALEZ MONTES'],
            ['order' => 'ORD-1057', 'claim' => '3150510423989', 'name' => 'MIRATHA CASTELLANO'],
            ['order' => 'ORD-1073', 'claim' => '3150510423595', 'name' => 'JOSE LA PAZ LINARES BETANCOURT'],
            ['order' => 'ORD-1074', 'claim' => '3150510423597', 'name' => 'FRANNEY YANINA ALCANTARA GLAS'],
            ['order' => 'ORD-1075', 'claim' => '3150510423598', 'name' => 'CAMILA VALENTINA SAEZ CHACIN'],
            ['order' => 'ORD-1076', 'claim' => '150510423601', 'name' => 'JOSEFHIN MADELEYN CHACIN GUTIERREZ'],
            ['order' => 'ORD-1077', 'claim' => '150510423603', 'name' => 'PACHECO OSMAR YFRAIN'],
            ['order' => 'ORD-1078', 'claim' => '3150510423610', 'name' => 'MARY ERNESTINA PACHECO'],
            ['order' => 'ORD-1079', 'claim' => '3150510423623', 'name' => 'CARMEN ADELA VARGAS MARTINEZ'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function tokens(string $name): array
    {
        $folded = strtr(mb_strtoupper(trim($name)), self::accents());
        $parts = preg_split('/[^A-Z0-9]+/u', $folded) ?: [];
        $stopwords = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'EL', 'Y', 'DA', 'DO', 'DAS', 'DOS'];

        $tokens = [];

        foreach ($parts as $part) {
            if (! is_string($part) || strlen($part) < 3 || in_array($part, $stopwords, true)) {
                continue;
            }

            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    public static function matchScore(string $expected, string $actual): int
    {
        $expectedTokens = self::tokens($expected);
        $actualTokens = self::tokens($actual);
        $used = [];
        $score = 0;

        foreach ($expectedTokens as $token) {
            foreach ($actualTokens as $index => $candidate) {
                if (isset($used[$index]) || ! self::tokensMatch($token, $candidate)) {
                    continue;
                }

                $used[$index] = true;
                $score++;

                break;
            }
        }

        return $score;
    }

    /**
     * Iguales, o una sola letra de diferencia en palabras de 6 o más caracteres
     * (Figueria / Figueroa). Las cortas exigen igualdad para no cruzar nombres distintos.
     */
    private static function tokensMatch(string $left, string $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if (strlen($left) < 6 || strlen($right) < 6 || abs(strlen($left) - strlen($right)) > 1) {
            return false;
        }

        return levenshtein($left, $right) <= 1;
    }

    /**
     * Elige la orden cuyo paciente coincide con el nombre del listado.
     * Si dos candidatos empatan, no elige: hay que revisarlo a mano.
     *
     * @param  list<array{id: int, name: string}>  $candidates
     * @return array{id: int, name: string, score: int}|null
     */
    public static function pick(string $expected, array $candidates): ?array
    {
        $scored = [];

        foreach ($candidates as $candidate) {
            $score = self::matchScore($expected, $candidate['name']);

            if ($score < self::MINIMUM_NAME_SCORE) {
                continue;
            }

            $scored[] = [
                'id' => $candidate['id'],
                'name' => $candidate['name'],
                'score' => $score,
            ];
        }

        if ($scored === []) {
            return null;
        }

        usort($scored, fn (array $left, array $right): int => $right['score'] <=> $left['score']);

        if (count($scored) > 1 && $scored[0]['score'] === $scored[1]['score']) {
            return null;
        }

        return $scored[0];
    }

    /**
     * Las cotizaciones anteriores al % por ítem guardan un % global. Se reparte
     * en cada línea, igual que al abrirlas para editar, para que la factura
     * cobre el total de venta y no solo el costo.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function itemsWithSaleProfit(array $items, mixed $legacyPercentage): array
    {
        if (QuoteLinePricing::usesItemPricing($items)) {
            return $items;
        }

        $percentage = QuoteLinePricing::percentage($legacyPercentage);

        return array_map(function (mixed $item) use ($percentage): mixed {
            if (! is_array($item)) {
                return $item;
            }

            if (QuoteLinePricing::percentage($item['profit_percentage'] ?? null) !== null) {
                return $item;
            }

            $item['profit_percentage'] = $percentage;

            return $item;
        }, $items);
    }

    /**
     * @param  array{order: string, claim: string, name: string}  $row
     * @return array{
     *     order: string,
     *     claim: string,
     *     expected_name: string,
     *     action: string,
     *     detail: string,
     *     patient: string|null,
     *     order_id: int|null,
     *     quote_id: int|null,
     *     case_id: int|null,
     *     coordination_id: int|null,
     *     total_usd: float|null,
     *     order_status: string|null
     * }
     */
    public static function assessRow(array $row): array
    {
        $base = [
            'order' => $row['order'],
            'claim' => TelemedicineCaseClaimNumber::normalize($row['claim']),
            'expected_name' => $row['name'],
            'action' => self::ACTION_SKIP,
            'detail' => '',
            'patient' => null,
            'order_id' => null,
            'quote_id' => null,
            'case_id' => null,
            'coordination_id' => null,
            'total_usd' => null,
            'order_status' => null,
        ];

        if (($problem = TelemedicineCaseClaimNumber::problem($base['claim'])) !== null) {
            return [...$base, 'detail' => $problem];
        }

        $orders = OperationServiceOrder::query()
            ->where('order_number', $row['order'])
            ->with(['operationCoordinationService.telemedicinePatient', 'operationCoordinationService.telemedicineCase'])
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            return [...$base, 'detail' => 'No existe esa orden de servicio.'];
        }

        $candidates = $orders
            ->map(function (OperationServiceOrder $order): array {
                $coordination = $order->operationCoordinationService;

                return [
                    'id' => (int) $order->getKey(),
                    'name' => trim((string) ($coordination?->telemedicinePatient?->full_name ?? '')),
                ];
            })
            ->all();

        $match = self::pick($row['name'], $candidates);

        if ($match === null) {
            $names = collect($candidates)->pluck('name')->filter()->implode(' · ');

            return [...$base, 'detail' => 'El paciente de la orden no coincide con el listado'.($names !== '' ? ': '.$names.'.' : '.')];
        }

        /** @var OperationServiceOrder $order */
        $order = $orders->firstWhere('id', $match['id']);
        $coordination = $order->operationCoordinationService;
        $case = $coordination?->telemedicineCase;
        $base['order_id'] = (int) $order->getKey();
        $base['patient'] = $match['name'];
        $base['order_status'] = (string) $order->status;
        $base['coordination_id'] = $coordination instanceof OperationCoordinationService ? (int) $coordination->getKey() : null;
        $base['case_id'] = $case instanceof TelemedicineCase ? (int) $case->getKey() : null;

        if (! $coordination instanceof OperationCoordinationService || ! $case instanceof TelemedicineCase) {
            return [...$base, 'detail' => 'La orden no tiene servicio médico o caso de telemedicina.'];
        }

        $currentClaim = TelemedicineCaseClaimNumber::normalize($case->claim_number);

        if ($currentClaim !== '' && $currentClaim !== $base['claim']) {
            return [...$base, 'detail' => 'El caso '.$case->code.' ya tiene otro N.º de siniestro ('.$currentClaim.').'];
        }

        $quotes = OperationQuoteGenerator::query()
            ->where('operation_service_order_id', $order->getKey())
            ->where('status', OperationQuoteGenerator::STATUS_APPROVED)
            ->where('is_courtesy', false)
            ->where('type_service', 'MEDICAMENTOS')
            ->orderBy('id')
            ->get();

        if ($quotes->isEmpty()) {
            return [...$base, 'detail' => 'No hay una cotización de medicamentos aprobada para esta orden.'];
        }

        $open = $quotes->filter(function (OperationQuoteGenerator $quote): bool {
            if (blank($quote->operation_medication_invoice_id)) {
                return true;
            }

            $invoice = OperationMedicationInvoice::query()->find($quote->operation_medication_invoice_id);

            return ! $invoice instanceof OperationMedicationInvoice
                || $invoice->status === OperationMedicationInvoice::STATUS_ANNULLED;
        })->values();

        if ($open->isEmpty()) {
            $number = OperationMedicationInvoice::query()->find($quotes->first()?->operation_medication_invoice_id);

            return [
                ...$base,
                'action' => self::ACTION_ALREADY,
                'quote_id' => (int) $quotes->first()->getKey(),
                'detail' => 'Ya tiene la factura '.($number instanceof OperationMedicationInvoice ? $number->displayNumber() : 'vinculada').'.',
            ];
        }

        if ($open->count() !== 1) {
            return [...$base, 'detail' => 'Hay '.$open->count().' cotizaciones aprobadas sin factura. Hay que elegir una a mano.'];
        }

        if (filled($open->first()->operation_medication_invoice_id)) {
            return [...$base, 'quote_id' => (int) $open->first()->getKey(), 'detail' => 'La cotización apunta a una factura anulada. No se emite otra automáticamente.'];
        }

        /** @var OperationQuoteGenerator $quote */
        $quote = $open->first();
        $items = self::itemsWithSaleProfit(is_array($quote->items) ? $quote->items : [], $quote->porcentaje_ganancia);
        $totals = QuoteLinePricing::totals($items);
        $saleTotal = $totals['total'];
        $quoteTotal = round((float) $quote->total, 2);

        if ($saleTotal === null || $saleTotal <= 0 || $totals['priced'] !== $totals['count']) {
            return [...$base, 'quote_id' => (int) $quote->getKey(), 'detail' => 'La cotización no tiene precio de venta en todos los ítems.'];
        }

        if (abs($saleTotal - $quoteTotal) > self::TOTAL_TOLERANCE_USD) {
            return [
                ...$base,
                'quote_id' => (int) $quote->getKey(),
                'total_usd' => $saleTotal,
                'detail' => 'El total de las líneas (US$ '.number_format($saleTotal, 2, '.', '').') no cuadra con el total de la cotización (US$ '.number_format($quoteTotal, 2, '.', '').').',
            ];
        }

        try {
            QuoteInvoicePayer::snapshot($coordination, OperationMedicationInvoice::PAYER_PATIENT, null);
        } catch (MedicationInvoiceException $exception) {
            return [...$base, 'quote_id' => (int) $quote->getKey(), 'total_usd' => $saleTotal, 'detail' => $exception->getMessage()];
        }

        $detail = 'Cotización '.ServiceOrderFlowTrace::quoteLabel($quote).' · orden '.$order->status.' · US$ '.number_format($saleTotal, 2, '.', '');

        if (abs($saleTotal - $quoteTotal) >= 0.01) {
            $detail .= ' (la cotización guardó US$ '.number_format($quoteTotal, 2, '.', '').'; la diferencia es de redondeo)';
        }

        return [
            ...$base,
            'action' => self::ACTION_ISSUE,
            'quote_id' => (int) $quote->getKey(),
            'total_usd' => $saleTotal,
            'detail' => $detail,
        ];
    }

    /**
     * @param  array{order: string, claim: string, name: string}  $row
     *
     * @throws MedicationInvoiceException
     */
    public static function issue(array $row, User $user): OperationMedicationInvoice
    {
        $decision = self::assessRow($row);

        if ($decision['action'] !== self::ACTION_ISSUE || $decision['quote_id'] === null || $decision['case_id'] === null || $decision['coordination_id'] === null) {
            throw new MedicationInvoiceException($decision['detail'] !== '' ? $decision['detail'] : 'Esta fila no se puede facturar.');
        }

        return DB::transaction(function () use ($decision, $user): OperationMedicationInvoice {
            $quote = OperationQuoteGenerator::query()->whereKey($decision['quote_id'])->lockForUpdate()->first();
            $coordination = OperationCoordinationService::query()->whereKey($decision['coordination_id'])->lockForUpdate()->first();
            $case = TelemedicineCase::query()->whereKey($decision['case_id'])->lockForUpdate()->first();

            if (! $quote instanceof OperationQuoteGenerator || ! $coordination instanceof OperationCoordinationService || ! $case instanceof TelemedicineCase) {
                throw new MedicationInvoiceException('La cotización o el caso ya no están disponibles.');
            }

            if (filled($quote->operation_medication_invoice_id)) {
                $existing = OperationMedicationInvoice::query()->find($quote->operation_medication_invoice_id);

                if ($existing instanceof OperationMedicationInvoice && $existing->status !== OperationMedicationInvoice::STATUS_ANNULLED) {
                    return $existing;
                }

                if ($existing instanceof OperationMedicationInvoice) {
                    throw new MedicationInvoiceException('La cotización apunta a una factura anulada. No se emite otra automáticamente.');
                }
            }

            $currentClaim = TelemedicineCaseClaimNumber::normalize($case->claim_number);

            if ($currentClaim === '') {
                TelemedicineCaseClaimNumber::set($case, $decision['claim'], null, $user);
            } elseif ($currentClaim !== $decision['claim']) {
                throw new MedicationInvoiceException('El caso ya tiene otro N.º de siniestro ('.$currentClaim.').');
            }

            $stamped = self::itemsWithSaleProfit(is_array($quote->items) ? $quote->items : [], $quote->porcentaje_ganancia);
            $snapshot = QuoteInvoicePayer::snapshot($coordination, OperationMedicationInvoice::PAYER_PATIENT, null);

            $quote->items = $stamped;
            $quote->syncOriginalAttribute('items');
            $quote->forceFill([
                'generates_invoice' => true,
                ...$snapshot,
                'updated_by' => $user->name,
            ])->save();

            $quote->items = $stamped;
            $quote->syncOriginalAttribute('items');

            $invoice = QuoteInvoiceIssuer::issueForApprovedQuote($coordination, $quote, $user);

            if (! $invoice instanceof OperationMedicationInvoice) {
                throw new MedicationInvoiceException('No se emitió la factura de la orden '.$decision['order'].'.');
            }

            $order = OperationServiceOrder::query()->find($decision['order_id']);
            MedicationInvoiceIssuer::appendCoordinationLog(
                $coordination,
                'Factura '.$invoice->displayNumber().' registrada por '.$user->name
                .' a nombre del paciente, desde la cotización ya aprobada de la orden '.($order?->order_number ?: $decision['order'])
                .'. N.º de siniestro '.$invoice->claim_number.'.',
                (string) $user->name,
                $user->getKey(),
            );

            return $invoice;
        });
    }

    /**
     * @return array<string, string>
     */
    private static function accents(): array
    {
        return [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
            'Ñ' => 'N',
        ];
    }
}
