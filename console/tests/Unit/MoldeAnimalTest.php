<?php

namespace Tests\Unit;

use App\Support\MoldePersonagem;
use PHPUnit\Framework\TestCase;

/** Moldes de animal (2026-12-09): fêmea e macho, escolhidos só quando a vision diz que é animal. */
class MoldeAnimalTest extends TestCase
{
    public function test_animal_com_sexo_dito_escolhe_o_molde_do_sexo(): void
    {
        $this->assertSame(MoldePersonagem::ANIMAL_FEMEA, MoldePersonagem::detectar(['subject' => 'animal'], 'Female Dachshund, red coat. NO male anatomy.'));
        $this->assertSame(MoldePersonagem::ANIMAL_MACHO, MoldePersonagem::detectar(['subject' => 'animal'], 'Male beagle, tricolor'));
        $this->assertSame(MoldePersonagem::ANIMAL_FEMEA, MoldePersonagem::detectar(['subject' => 'animal'], 'dachshund', 'uma cadela salsicha'));
    }

    public function test_animal_sem_sexo_dito_fica_sem_molde(): void
    {
        $this->assertNull(MoldePersonagem::detectar(['subject' => 'animal'], 'red fox, bushy tail'));
    }

    public function test_pessoa_com_bicho_continua_no_molde_de_gente(): void
    {
        $this->assertSame('Molde: Mulher', MoldePersonagem::detectar(['subject' => 'human'], 'A woman holding a female dog'));
    }
}
