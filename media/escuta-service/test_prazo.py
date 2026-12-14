import threading
import time
import unittest

import server


class TestPrazo(unittest.TestCase):
    def test_vaga_livre_entrega_na_hora(self):
        v = threading.BoundedSemaphore(1)
        self.assertIs(server.pegar_vaga(1, v), v)

    def test_sem_vaga_desiste_dentro_da_espera_e_nao_fica_na_fila(self):
        v = threading.BoundedSemaphore(1)
        v.acquire()  # a única vaga está ocupada por outra conferência
        t0 = time.monotonic()
        with self.assertRaises(server.SemVaga):
            server.pegar_vaga(0.2, v)
        self.assertLess(time.monotonic() - t0, 1.0)

    def test_vaga_liberada_durante_a_espera_serve(self):
        v = threading.BoundedSemaphore(1)
        v.acquire()
        threading.Timer(0.1, v.release).start()
        self.assertIs(server.pegar_vaga(2, v), v)

    def test_prazo_esgota(self):
        agora = [100.0]
        p = server.Prazo(10, agora=lambda: agora[0])
        p.conferir("início")  # ainda dentro
        agora[0] = 111.0
        self.assertLess(p.restante(), 0)
        with self.assertRaises(server.PrazoEsgotado):
            p.conferir("download")

    def test_prazo_do_servico_fica_abaixo_do_do_cliente(self):
        # O cliente do engine desiste em 90 s (engine/internal/provider/escuta).
        self.assertLess(server.PRAZO_TOTAL, 90)
        self.assertLess(server.ESPERA_VAGA, server.PRAZO_TOTAL)


if __name__ == "__main__":
    unittest.main()
