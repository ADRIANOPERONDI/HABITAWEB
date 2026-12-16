<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Base de endereços do IBGE (CNEFE, Censo 2022), usada para geocodificar.
 *
 * Existe porque o OpenStreetMap, sozinho, não posiciona imóvel em cidade
 * pequena: ele não tem numeração de porta, devolve um ponto só por rua e não
 * conhece linha rural — então dezenas de imóveis caíam empilhados na mesma
 * esquina ou no centro da cidade. O CNEFE traz cada endereço visitado pelo
 * Censo com latitude e longitude.
 *
 * `geo_municipios` é o controle de quais cidades já foram importadas: o
 * geocoder registra a cidade como `pendente` na primeira vez que precisa dela
 * (ainda sem código do IBGE, que só o importador descobre) e o cron importa.
 *
 * `geo_enderecos` guarda só o que a consulta usa. As chaves (`logradouro_key`,
 * `localidade_key`) são a forma canônica de LogradouroKey — a mesma função
 * roda na importação e na consulta, senão os dois lados não se encontram.
 */
class CreateGeoEnderecosTables extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'cidade_key'      => ['type' => 'VARCHAR', 'constraint' => 120],
            'uf'              => ['type' => 'CHAR', 'constraint' => 2],
            'cod_ibge'        => ['type' => 'INT', 'null' => true],
            'status'          => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pendente'],
            'total_enderecos' => ['type' => 'INT', 'default' => 0],
            'importado_em'    => ['type' => 'TIMESTAMP', 'null' => true],
            'tentado_em'      => ['type' => 'TIMESTAMP', 'null' => true],
            'ultimo_erro'     => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'created_at'      => ['type' => 'TIMESTAMP', 'null' => true],
            'updated_at'      => ['type' => 'TIMESTAMP', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['cidade_key', 'uf'], 'uq_geo_municipios_cidade_uf');
        $this->forge->createTable('geo_municipios');

        $this->forge->addField([
            'id'             => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'municipio_id'   => ['type' => 'BIGINT', 'unsigned' => true],
            'logradouro_key' => ['type' => 'VARCHAR', 'constraint' => 160],
            'numero'         => ['type' => 'INT', 'null' => true],
            'localidade_key' => ['type' => 'VARCHAR', 'constraint' => 120],
            'latitude'       => ['type' => 'DECIMAL', 'constraint' => '10,7'],
            'longitude'      => ['type' => 'DECIMAL', 'constraint' => '10,7'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['municipio_id', 'logradouro_key', 'numero'], false, false, 'idx_geo_enderecos_rua');
        $this->forge->addKey(['municipio_id', 'localidade_key'], false, false, 'idx_geo_enderecos_localidade');
        $this->forge->addForeignKey('municipio_id', 'geo_municipios', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('geo_enderecos');
    }

    public function down()
    {
        $this->forge->dropTable('geo_enderecos', true);
        $this->forge->dropTable('geo_municipios', true);
    }
}
