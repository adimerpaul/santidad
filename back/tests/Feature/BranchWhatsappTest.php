<?php

namespace Tests\Feature;

use App\Services\TiendaWebService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class BranchWhatsappTest extends TestCase
{
    public function test_contacts_use_unified_central_whatsapp_with_branch_consultation_link(): void
    {
        config([
            'cache.default' => 'array',
            'services.whatsapp_webhook.central_number' => '59178882352',
        ]);
        Cache::put('tienda_web_agencias', [[
            'id' => 1, 'nombre' => 'Sucursal prueba', 'direccion' => 'Oruro',
            'whatsapp' => 'https://walink.co/224178',
            'whatsapp_turno_2' => '+591 72319869',
        ]], 60);

        $branches = app(TiendaWebService::class)->sucursales();
        $branch = $branches->first();
        $this->assertSame('59178882352', $branch->whatsapp);
        $this->assertSame(
            'https://wa.me/59178882352?text=' . rawurlencode('Hola, deseo realizar una consulta en la sucursal Sucursal prueba: '),
            $branch->whatsappHref
        );
        $this->assertNull($branch->whatsappTurno2Href);
        $html = view('tienda.partials.sucursales', ['sucursales' => $branches])->render();
        $this->assertStringContainsString('Consultar en esta <strong>sucursal</strong>', $html);
        $this->assertStringNotContainsString('Turno 1', $html);
        $this->assertStringNotContainsString('Turno 2', $html);
        $this->assertStringNotContainsString('https://walink.co/224178', $html);

        Cache::put('tienda_web_agencias', [
            ['id' => 1, 'nombre' => 'FCIA SANTIDAD-DIVINA S.R.L. 1', 'direccion' => 'Velazco Galvarro Nº 2268'],
            ['id' => 2, 'nombre' => 'FCIA SANTIDAD-DIVINA S.R.L. 2', 'direccion' => 'San Felipe Nº 500'],
        ], 60);
        $realBranches = app(TiendaWebService::class)->sucursales();
        $this->assertSame('SANTIDAD-DIVINA S.R.L. 1', $realBranches[0]->nombre);
        $this->assertSame('SANTIDAD-DIVINA S.R.L. 2', $realBranches[1]->nombre);
        $realHtml = view('tienda.partials.sucursales', ['sucursales' => $realBranches])->render();
        $this->assertStringContainsString('>SANTIDAD-DIVINA S.R.L. 1<', $realHtml);
        $this->assertStringContainsString('>SANTIDAD-DIVINA S.R.L. 2<', $realHtml);
    }
}
