<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Quão precisa é a coordenada do imóvel.
 *
 * Sem isso não dá para distinguir um pino que está em cima do endereço de um
 * que está "em algum lugar da rua" ou no centro do bairro — e a origem (Simob)
 * manda a maioria dos imóveis sem número. A precisão serve para duas coisas:
 * o painel avisa a imobiliária de quais pinos vale a pena conferir, e o
 * reprocessamento sabe o que ainda pode melhorar.
 *
 * Valores: numero | esquina | rua | localidade | bairro | cidade.
 * NULL = coordenada antiga, calculada antes desta coluna existir.
 * Pino posto à mão continua marcado por `coordenadas_manuais`, não aqui.
 */
class AddGeoPrecisaoToProperties extends Migration
{
    public function up()
    {
        $this->forge->addColumn('properties', [
            'geo_precisao' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => true,
                'after'      => 'coordenadas_manuais',
            ],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('properties', 'geo_precisao');
    }
}
