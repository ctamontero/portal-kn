<?php

namespace Tests\Feature;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.11.2 · Menú lateral por secciones plegables, igual que el SICF-RD. */
class SideMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    private function menu(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    public function test_every_section_is_a_details_that_opens_and_closes(): void
    {
        $html = $this->actingAs($this->userWithRoles('superusuario'))->get(route('orders.index'))->assertOk()->getContent();
        $x = $this->menu($html);
        $groups = $x->query('//aside[@id="menu-lateral"]//details[contains(@class,"menu-grupo")]');
        $this->assertSame(4, $groups->length);
        $names = [];
        foreach ($groups as $g) {
            /** @var DOMElement $g */
            // Un <summary> como primer hijo es lo que hace que el <details> abra y cierre al tocar el título
            $first = $x->query('./*[1]', $g)->item(0);
            $this->assertSame('summary', $first->nodeName);
            $this->assertStringContainsString('menu-seccion', $first->getAttribute('class'));
            $this->assertNotSame('', trim($first->textContent));
            // Contraída en el HTML: la abre el script si es la de la página actual o si el usuario la abrió
            $this->assertFalse($g->hasAttribute('open'), 'La sección '.$g->getAttribute('data-grupo').' no debe venir abierta');
            $this->assertGreaterThan(0, $x->query('./a', $g)->length);
            $names[] = $g->getAttribute('data-grupo');
        }
        $this->assertSame(['operacion', 'personal', 'administracion', 'mi-cuenta'], $names);

        // El enlace activo queda dentro de su sección (la que el script abre al cargar)
        $active = $x->query('//details[@data-grupo="operacion"]/a[contains(concat(" ", normalize-space(@class), " "), " on ")]');
        $this->assertSame(1, $active->length);
        $this->assertSame('Órdenes de trabajo', trim($active->item(0)->textContent));

        // Logo y nombre abren o cierran todas; se recuerda lo abierto y la posición del menú
        $this->assertSame('button', $x->query('//*[@id="menu-todo"]')->item(0)->nodeName);
        $this->assertStringContainsString("g.open = abiertos.indexOf(g.dataset.grupo) !== -1 || g.querySelector('a.on') !== null", $html);
        $this->assertStringContainsString("portalkn.menu.posicion", $html);
        $this->assertStringContainsString("'pagehide'", $html);
        $this->assertStringContainsString('css/portal.css?v='.config('portalkn.version'), $html);
    }

    public function test_technician_sees_only_their_sections_and_counters(): void
    {
        $html = $this->actingAs($this->userWithRoles('tecnico'))->get(route('my-profile'))->assertOk()->getContent();
        $x = $this->menu($html);
        $names = [];
        foreach ($x->query('//details[contains(@class,"menu-grupo")]') as $g) {
            $names[] = $g->getAttribute('data-grupo');
        }
        $this->assertSame(['operacion', 'mi-cuenta'], $names);
        $this->assertSame(1, $x->query('//details[@data-grupo="mi-cuenta"]/a[contains(@class,"on")]')->length);
    }

    public function test_styles_keep_the_menu_vertical_on_phones(): void
    {
        $css = (string) file_get_contents(public_path('css/portal.css'));
        $this->assertStringContainsString('.menu-grupo{border-top:1px solid rgba(255,255,255,.09)}', $css);
        $this->assertStringContainsString('.menu-grupo[open]>.menu-seccion::after{transform:rotate(45deg)}', $css);
        $this->assertStringContainsString('font-weight:700', $css);
        $this->assertStringNotContainsString('.side{flex-direction:row', $css);
        $this->assertStringNotContainsString('.nav-title{display:none}', $css);
    }
}
