<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HeyGen no catálogo, revisto em 2026-12-11 (pedido do produto: "avatar 6 vai ser principal,
 * coloca o nome, manter heygen video, tem heygen audio, vamos colocar também e corrigir os custos"
 * + "coloca os inglês").
 *
 * Preços oficiais (tabela da HeyGen oficial em 2026-12-11), regra do catálogo de
 * 200 créditos por US$:
 *  - Avatar 6 Turbo: 1080p US$ 0,05/s · 2K US$ 0,0875/s.  Avatar 6: 1080p US$ 0,10/s · 2K US$ 0,145/s.
 *    No catálogo de vídeo o preço é o de 10 s em 1080p (100 e 200 créditos); o Apresentador cobra
 *    por segundo (HeygenStudioController).
 *  - Video 1 (t2v/i2v) a 768p: US$ 0,035/s → 5 s = 35 créditos, 10 s = 70.
 *  - Voice 1: US$ 15 por 1 M de caracteres; Turbo: US$ 4 por 1 M. Cobrança por caractere
 *    (GenPayload::custoNarracao, capabilities.heygen.micro_usd_por_milhao_chars), mínimo 1 crédito.
 *    cost_basis_micro = custo de 1.000 caracteres.
 *
 * Vozes: as 11 públicas em português e as 50 primeiras em inglês que a API pública devolve
 * (GET /v3/models/audio/voices?type=public, lido em 2026-12-11). Há 2.728 em inglês, demais para
 * uma lista; estas cobrem EUA, Reino Unido, Austrália, Canadá, Irlanda, Índia e Nigéria.
 *
 * O "HeyGen Avatar" genérico (sem motor definido) sai da lista: o Avatar 6 o substitui.
 */
return new class extends Migration
{
    private const VOZES = <<<'JSON'
[
    {
        "id": "d703f08d1ef34302a36945aa3efc7b3f",
        "name": "Murilo",
        "gender": "masculina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://resource2.heygen.ai/voice_preview/wzvW3dnWbpwHSkZFUKo9.mp3"
    },
    {
        "id": "e808da2329754929803c8bd98dc36857",
        "name": "Lucilene",
        "gender": "feminina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://resource2.heygen.ai/voice_preview/TCdWaNVZjwYds8hop36r.mp3"
    },
    {
        "id": "9ce5f601f9e04382bb26141d5a3f839d",
        "name": "Afonso",
        "gender": "masculina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://resource2.heygen.ai/voice_preview/xx0reTOyunOIWIY1ghDr.mp3"
    },
    {
        "id": "a8c7b58e38c44719b3ab36342f080e95",
        "name": "Thaís",
        "gender": "feminina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://resource2.heygen.ai/voice_preview/upofFV94ohMu5Q4w9zPY.mp3"
    },
    {
        "id": "430e94bfa9d141ab9f688953aa7ba892",
        "name": "Matilde",
        "gender": "feminina",
        "accent": "Portugal",
        "language": "pt-PT",
        "preview_url": "https://resource2.heygen.ai/voice_preview/xa1qIqP1V00NcQl4ST2u.mp3"
    },
    {
        "id": "8514c9f3863c454d80cb32d1488d4e63",
        "name": "Lourdes",
        "gender": "feminina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://resource2.heygen.ai/voice_preview/mwfPMTc1rKOtnFb1K5Pb.mp3"
    },
    {
        "id": "99ee061209a142edb7e167ab627a8c32",
        "name": "Regina",
        "gender": "feminina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://files2.heygen.ai/voice-design/previews/455543aac4bcfe345b5cbb12eff977b2f28d0c8a9ca4cfef6dc0a2cfb5b4acbf.wav?Expires=1797465600&Signature=ZrxiNfKbqjgkYwlSFkrs59GvVnBHJCu-oHqQF9ApIe8vdReSyiGKMF8QhPM006TGw2FiCby8aliHmj6p6kWgLAU~2Ce3OkvQhqOAeht7czlSWR92EDHu2W1A-vKjkHzJV1JLYgfogrILtuNzCWIsHGckaJJx9pBy0is3~rGwXvLAylJsPYhDnPtdDeEe2NZrQ8EsaIv4ISDN4kO5YUGfHbP2N6b52GtUmENo~Ws9CbP15Xb~~gzJh-r0KFxCzrngioJ9PaaT4y8AIcehJsAna4r2nJ18hk1nEw43stjy~v1Z8BXbsMB91LlbF-ZHnuJY0UzaAxgjWCqurB9tQdKlDQ__&Key-Pair-Id=K3H8X2ML80PLF9"
    },
    {
        "id": "e50970adfd2943cfb331a85a26ddbd3f",
        "name": "Thiago",
        "gender": "masculina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://files2.heygen.ai/voice-design/previews/1067f7e2f985da4790ad773e6c7e5b313399cdc0928e65dcdf037666355c32d8.wav?Expires=1797465600&Signature=e5jcoZPminubeIl1-SrgZWP~VdSQXwB-sG5FsJngGKn4x-~RYZxd98ou20LhQQ2Mg52vwvzRx9PXDmgwdcsd6~46btyW9kowctiySesp5O9YJVye4ApDyqcwtaIaNALOf4bwq8ttMnqB9sWEjb4z5YzNtRLfvOxd-cx~lfv83W81wOZ8m7Rt4YfIyqMDpK7bNpWyiuUza3UwCErfSgt~xiBxRr56ApaXgI8tkZqpnIvqTlWaRAexOC1o51JYoF~jlok2X8gFBslPbADUuB4qql2HCTg61xGFYMElPRYBo4X4L0Y3f-kPfVEy6A7RgGdwJJcupd8maL7jNPlCvyElBA__&Key-Pair-Id=K3H8X2ML80PLF9"
    },
    {
        "id": "e53736ed385f4b9f9dc8635a4eef3b4f",
        "name": "Rogerio",
        "gender": "masculina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://resource2.heygen.ai/voice_preview/qzkSOIXp5ABLFQtseVB8.mp3"
    },
    {
        "id": "f4ca62d905da4765a7b57aac56241a22",
        "name": "Duarte",
        "gender": "masculina",
        "accent": "Portugal",
        "language": "pt-PT",
        "preview_url": "https://resource2.heygen.ai/voice_preview/e0KR5ABUA2G2lQB40wUA.mp3"
    },
    {
        "id": "f4dc0589a4d54da4accb3354b0a301c0",
        "name": "Priscila",
        "gender": "feminina",
        "accent": "Brasil",
        "language": "pt-BR",
        "preview_url": "https://files2.heygen.ai/voice-design/previews/ccb7234cf330abb0b40f414bdb689696f840e51e6400e975231c8110b245eabe.wav?Expires=1797465600&Signature=ewbFqHaGT0TeKMI0hO5WO2irS94tZiZy67u~-01r0igAaKAmJvZz-JJz4w10g2AQ4rFWstEtij7vO1Vu9w6D7ZOIzFU~qStO46RtDVGqNFc8uP3MjQcTuZP8GVYQ4wRDTi7P~kvKUGIpYkw8iiDHBWOQsT76QcJocNUodB18NXLUhToyhR7EMtxgdkhQFi0aAIUckfbdrzeHVFPTHobXbDG~rveQL5UfeUupxxtO4UmoTb5~JR8ZnzZ8gTcfyeI8ZVTypDdKb0GecN9CoPJqpTGS-B2iwXmkhbSPNciG9DTGeS3V~J0xhfss-lkFVI8lWz6J2GC3mM7AQSkdTEfOkA__&Key-Pair-Id=K3H8X2ML80PLF9"
    },
    {
        "id": "330290724a1b470fb63153f34d4c0183",
        "name": "Annie",
        "gender": "feminina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/text_to_speech/561ac7e163fa4d42a9115b5db9beeaf6/330290724a1b470fb63153f34d4c0183/id=8a40de08-a60e-4d1a-8d03-066c135ebb93&locale=en-US.wav"
    },
    {
        "id": "31001ed1e3e54c79a88458cb03ca123a",
        "name": "Leanne",
        "gender": "feminina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/ceD53EtTVSbmM0NwgWbq.mp3"
    },
    {
        "id": "80b17a1be1594e578b92c0ddf4a37fc8",
        "name": "Lewis",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/ADng00vV7KxsfBihH1uE.mp3"
    },
    {
        "id": "84bc506c91674034aa1d32e22903f627",
        "name": "Deirdre",
        "gender": "feminina",
        "accent": "Irlanda",
        "language": "en-IE",
        "preview_url": "https://resource2.heygen.ai/voice_preview/9skrqi8qxNUtck0rAO6i.mp3"
    },
    {
        "id": "c30ecab014cb4a8d816d07f6b2b625c8",
        "name": "Brodie",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/1MuAmkGUvVnnkSQfVuTv.mp3"
    },
    {
        "id": "4270665fc47f44aa989c093bb3dc2b99",
        "name": "Janet",
        "gender": "feminina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/MPwot9dm6HXzLQXdGPXv.mp3"
    },
    {
        "id": "b5c5b28db1ea408abc7d851202983bdb",
        "name": "Roderic",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/fhj0pCUvhyKkX6dcT9o2.mp3"
    },
    {
        "id": "f264d09b4320461b9873abbe9283b505",
        "name": "Prudence",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/7q4FFGn21lSX6yWr2uzg.mp3"
    },
    {
        "id": "9252544abbc04ed48ecb2e7394cdf5f3",
        "name": "Braith",
        "gender": "masculina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/1ewfmLUJI4eIbvMY9qRe.mp3"
    },
    {
        "id": "e0f19302aa394eea8090b45ba677fcbc",
        "name": "Tarni",
        "gender": "feminina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/MflICSjmdNEvdEGIerZn.mp3"
    },
    {
        "id": "f9a2c5a6b6be456a8ed59dac8a319f2a",
        "name": "Lachie",
        "gender": "masculina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/bwRwLrZUNO2Urk5MYmA7.mp3"
    },
    {
        "id": "776f9d2ff401499a8f1f2bcb4ca46004",
        "name": "Joanna",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/u56ezlTUm6VNNPHEHPlA.mp3"
    },
    {
        "id": "a3a4aa242aaf431ea8ec2c4b3bb332fa",
        "name": "Wade",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/RPFp9jEl9ORvq3vByBde.mp3"
    },
    {
        "id": "95d52e056b7b495dab8f090b44fa2ec4",
        "name": "Cassidy",
        "gender": "feminina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/E8kjoGXP4Kt2kmJ94ud3.mp3"
    },
    {
        "id": "129cbbad06554f28a7351d192221cb1e",
        "name": "Devansh",
        "gender": "masculina",
        "accent": "Índia",
        "language": "en-IN",
        "preview_url": "https://resource2.heygen.ai/voice_preview/uWBOUnTypQIvqrWES4V8.mp3"
    },
    {
        "id": "fd9050d8553349daa13a36a5a3f2fe49",
        "name": "Bronwyn",
        "gender": "feminina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/JNNbLSZWkE9DGHgN9U0B.mp3"
    },
    {
        "id": "b50db2127b854791b6e16815c3e9b824",
        "name": "Alistaire",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/5Kc0rj6N0dZeUCLo6gFt.mp3"
    },
    {
        "id": "707bf8ae1794471f9126e12310a16dff",
        "name": "Morven",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/oSpk2KdUHHGxBHQqByp6.mp3"
    },
    {
        "id": "f49763c1a284420b8f25f16472d8738e",
        "name": "Garret",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/0RMvQetFq09Bde3sgUIW.mp3"
    },
    {
        "id": "96b762a3f37e44a78f3faf4d3490f96a",
        "name": "Neville",
        "gender": "masculina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/wK2AeDGGb5uMNZGCXciB.mp3"
    },
    {
        "id": "5fdd89567b6d4ccfacc94b143367ea63",
        "name": "Bryher",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/BRNMUCPnQX5Jp9OLxMIg.mp3"
    },
    {
        "id": "3a9207e83f88414699ef99a007c4c550",
        "name": "Jolyon",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/cJKuJeW1SV4yr7eJrzFU.mp3"
    },
    {
        "id": "1d9e45674c7b487fa61ff0cbaed0d1d4",
        "name": "Tori",
        "gender": "feminina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/o51LSEGlNM45BToA2533.mp3"
    },
    {
        "id": "8cbf663786c64ab689f5899956990789",
        "name": "Tushar",
        "gender": "masculina",
        "accent": "Índia",
        "language": "en-IN",
        "preview_url": "https://resource2.heygen.ai/voice_preview/9h6fGhiF4ddwqhjH3pu0.mp3"
    },
    {
        "id": "4845602c87bc4a3892908ec0c49f509c",
        "name": "Henrietta",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/N5WhdfLaFjAJP2kJBYnw.mp3"
    },
    {
        "id": "08dd93144fd74effb732d209d030078c",
        "name": "Hershel",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/TIMzR05RLl5KM7Z2LmeC.mp3"
    },
    {
        "id": "00e580506bd44675a7432225d76053ac",
        "name": "Deanne",
        "gender": "feminina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/fBE8PMrjPcVHmhrOEwCZ.mp3"
    },
    {
        "id": "eae6fca42aae4b78b992533e96ab43c9",
        "name": "Craig",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/xIftCkLXwMlzZ83I0CZf.mp3"
    },
    {
        "id": "8f71d16d1fa84544a4db41a18264d613",
        "name": "Hallie",
        "gender": "feminina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/tgpeIYYFyOUAem7NEdTk.mp3"
    },
    {
        "id": "910d15fbaf0c43edb2df86d64c4dfeff",
        "name": "Raghavan",
        "gender": "masculina",
        "accent": "Índia",
        "language": "en-IN",
        "preview_url": "https://resource2.heygen.ai/voice_preview/SP4ChDQKyzpX4SD1oYwl.mp3"
    },
    {
        "id": "49a8e7dda6a049f490f888546abee4bf",
        "name": "Chidi",
        "gender": "masculina",
        "accent": "Nigéria",
        "language": "en-NG",
        "preview_url": "https://resource2.heygen.ai/voice_preview/uKpH1aw7cWan4OG16S5c.mp3"
    },
    {
        "id": "da9659970e9d4250be76c3f628565bc7",
        "name": "Priti",
        "gender": "feminina",
        "accent": "Índia",
        "language": "en-IN",
        "preview_url": "https://resource2.heygen.ai/voice_preview/bbVSZsrH7hgGf3UY0NVD.mp3"
    },
    {
        "id": "7a155d5e64ba4ef2867c3341d75f3598",
        "name": "Jemmy",
        "gender": "masculina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/4jkdnpYY1PRWwsXg5Dym.mp3"
    },
    {
        "id": "527463ee4b2b458dafa661419d1846a6",
        "name": "Penelope",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/I1427P8A5N9IS5crcC6b.mp3"
    },
    {
        "id": "0c104eaa19e649b898057beef0094997",
        "name": "Willoughby",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/zOfY8g1agdOLXacTWKBd.mp3"
    },
    {
        "id": "48c9761b1fdb48678e5f351ffc464253",
        "name": "Aman",
        "gender": "masculina",
        "accent": "Índia",
        "language": "en-IN",
        "preview_url": "https://resource2.heygen.ai/voice_preview/QsRGLToYlXhqgcV8Zhmx.mp3"
    },
    {
        "id": "314e57d116b64159b40907ddaea4015e",
        "name": "Orlaith",
        "gender": "feminina",
        "accent": "Irlanda",
        "language": "en-IE",
        "preview_url": "https://resource2.heygen.ai/voice_preview/crCoSzOtJ4WCH9AJSriQ.mp3"
    },
    {
        "id": "991e44c70203403aabd0119611fae7c6",
        "name": "Trevin",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/k6IoJKlS4oS0SIGn4b7B.mp3"
    },
    {
        "id": "9cc364c4dadc444b87b4230e1923b151",
        "name": "Keeva",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/EsfCBD3EPenL3vkFJv8Q.mp3"
    },
    {
        "id": "0e9125f141ad4c94a79fbed1db8160ee",
        "name": "Gordon",
        "gender": "masculina",
        "accent": "Canadá",
        "language": "en-CA",
        "preview_url": "https://resource2.heygen.ai/voice_preview/pYknqvDrA1Um3mp7nQ8h.mp3"
    },
    {
        "id": "c318a6b1bab142849041019f58c97a6b",
        "name": "Janine",
        "gender": "feminina",
        "accent": "Austrália",
        "language": "en-AU",
        "preview_url": "https://resource2.heygen.ai/voice_preview/eHfmTOTVBo2QpCRyJxS6.mp3"
    },
    {
        "id": "bd24de5f981543f1a03dfbee6d4db375",
        "name": "Callan",
        "gender": "masculina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/dBMfG7QVcDVru1UR7KSb.mp3"
    },
    {
        "id": "d114bc5e92584f9e9b38988b2263ba5f",
        "name": "Ishan",
        "gender": "masculina",
        "accent": "Índia",
        "language": "en-IN",
        "preview_url": "https://resource2.heygen.ai/voice_preview/xebBFkMkEjyL0M34SGOq.mp3"
    },
    {
        "id": "3b34260d825f4f3391a0dfe32dd0bfe5",
        "name": "Sonia",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/IYC1tY8mY80aukiXLe1z.mp3"
    },
    {
        "id": "4fb113051a204040826fddb19f29c21c",
        "name": "Brock",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/VIZNCfVN28CDg741CZiT.mp3"
    },
    {
        "id": "dff185982cf84b91a246dace28badb71",
        "name": "Joelle",
        "gender": "feminina",
        "accent": "Canadá",
        "language": "en-CA",
        "preview_url": "https://resource2.heygen.ai/voice_preview/mUmX3tmEgS4DMOfj1cIT.mp3"
    },
    {
        "id": "80f988d41e454baa8d20e0e0ddfe050d",
        "name": "Keanu",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/4RwWDlSmUHK1t9eqRhdw.mp3"
    },
    {
        "id": "f3318f83c10547dba19f61533d80e258",
        "name": "Antonia",
        "gender": "feminina",
        "accent": "Reino Unido",
        "language": "en-GB",
        "preview_url": "https://resource2.heygen.ai/voice_preview/9j9VBx0z0zjYrEpynh8a.mp3"
    },
    {
        "id": "96e1496e44824d6890cc977c4276c8b7",
        "name": "Rowen",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/2XemV8xgQKGgPgsanoef.mp3"
    },
    {
        "id": "f91cc0b0eea44f8391f080d2de079ea2",
        "name": "Clay",
        "gender": "masculina",
        "accent": "EUA",
        "language": "en-US",
        "preview_url": "https://resource2.heygen.ai/voice_preview/lp0LFzIw8j3gDkvGCIb0.mp3"
    }
]
JSON;

    public function up(): void
    {
        $agora = now();
        $vozes = json_decode(self::VOZES, true, 512, JSON_THROW_ON_ERROR);

        DB::table('gen_models')->where('slug', 'vid-heygen-avatar-6-turbo')->update([
            'display_name' => 'HeyGen Avatar 6 Turbo (Apresentador · até 2K)',
            'cost_credits' => 100,
            'cost_basis_micro' => 500000,
            'sort_order' => 4,
            'updated_at' => $agora,
        ]);
        DB::table('gen_models')->where('slug', 'vid-heygen-avatar-6-pro')->update([
            'display_name' => 'HeyGen Avatar 6 (Apresentador · 2K)',
            'cost_credits' => 200,
            'cost_basis_micro' => 1000000,
            'sort_order' => 5,
            'updated_at' => $agora,
        ]);
        DB::table('gen_models')->where('slug', 'vid-heygen-avatar')->update([
            'is_active' => false,
            'updated_at' => $agora,
        ]);

        DB::table('gen_models')->where('slug', 'vid-heygen-video')->update([
            'display_name' => 'HeyGen Video 1 (Cena · Fotorrealismo)',
            'cost_credits' => 35,
            'cost_basis_micro' => 175000,
            'is_active' => true,
            'capabilities' => json_encode([
                'refs' => true,
                'refs_max' => 1,
                'upstream' => 'HeyGen',
                'durations' => [5, 10],
                'task_types' => ['Text to Video', 'Image to Video'],
                'resolutions' => ['768p'],
                'aspect_ratios' => ['16:9', '9:16'],
                'heygen' => [
                    'qualities' => [['key' => '768p', 'label' => '768p', 'extra' => new stdClass, 'p5' => 35, 'p10' => 70]],
                    'default_quality' => '768p',
                ],
            ]),
            'updated_at' => $agora,
        ]);

        foreach ([
            ['audio-heygen-voice-1', 'HeyGen Voice 1 (Narração · PT e EN)', 'heygen-voice-1', 15_000_000, 3],
            ['audio-heygen-voice-1-turbo', 'HeyGen Voice 1 Turbo (Narração · PT e EN · Rápida)', 'heygen-voice-1-turbo', 4_000_000, 4],
        ] as [$slug, $nome, $modelo, $microPorMilhao, $ordem]) {
            DB::table('gen_models')->updateOrInsert(['slug' => $slug], [
                'display_name' => $nome,
                'kind' => 'audio',
                'subtype' => 'text_to_speech',
                'provider' => 'heygen',
                'provider_model_id' => $modelo,
                'cost_credits' => 1,
                'cost_basis_micro' => intdiv($microPorMilhao, 1000),
                'capabilities' => json_encode([
                    'upstream' => 'HeyGen',
                    'task_types' => ['Text to Speech'],
                    'heygen' => ['micro_usd_por_milhao_chars' => $microPorMilhao, 'voices' => $vozes],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => $ordem,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);
        }
    }

    public function down(): void
    {
        $agora = now();
        DB::table('gen_models')->whereIn('slug', ['audio-heygen-voice-1', 'audio-heygen-voice-1-turbo'])->delete();
        DB::table('gen_models')->where('slug', 'vid-heygen-avatar-6-turbo')->update([
            'display_name' => 'Avatar 6 Turbo (Apresentador · até 2K)', 'cost_credits' => 45, 'cost_basis_micro' => 225000, 'updated_at' => $agora,
        ]);
        DB::table('gen_models')->where('slug', 'vid-heygen-avatar-6-pro')->update([
            'display_name' => 'Avatar 6 Pro (Apresentador · 2K Cinema)', 'cost_credits' => 85, 'cost_basis_micro' => 425000, 'updated_at' => $agora,
        ]);
        DB::table('gen_models')->where('slug', 'vid-heygen-avatar')->update(['is_active' => true, 'updated_at' => $agora]);
        DB::table('gen_models')->where('slug', 'vid-heygen-video')->update([
            'cost_credits' => 30,
            'cost_basis_micro' => 150000,
            'capabilities' => json_encode([
                'refs' => true, 'refs_max' => 1, 'upstream' => 'HeyGen', 'durations' => [5, 10],
                'task_types' => ['Text to Video', 'Image to Video'], 'resolutions' => ['768p', '480p', '2k'], 'aspect_ratios' => ['16:9', '9:16'],
            ]),
            'updated_at' => $agora,
        ]);
    }
};
