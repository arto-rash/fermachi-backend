<?php

/*
|--------------------------------------------------------------------------
| Where a listing is: Azerbaijan's cities and districts
|--------------------------------------------------------------------------
|
| The canonical list a listing's `city` is picked from. The slug is what is
| stored; names are per locale so every client renders the same place in its
| own language. lat/lng is the town centre (a district's administrative
| centre), used to place a listing on the map when the seller only named the
| place, and to find the nearest place when they only shared coordinates.
|
| Served verbatim by GET /api/cities, so a place added here reaches web and
| mobile without a client release.
*/

return [
    // Cities of republican subordination.
    'baku' => ['az' => 'Bakı', 'en' => 'Baku', 'ru' => 'Баку', 'lat' => 40.4093, 'lng' => 49.8671],
    'sumgayit' => ['az' => 'Sumqayıt', 'en' => 'Sumgayit', 'ru' => 'Сумгайыт', 'lat' => 40.5897, 'lng' => 49.6686],
    'ganja' => ['az' => 'Gəncə', 'en' => 'Ganja', 'ru' => 'Гянджа', 'lat' => 40.6828, 'lng' => 46.3606],
    'mingachevir' => ['az' => 'Mingəçevir', 'en' => 'Mingachevir', 'ru' => 'Мингечевир', 'lat' => 40.7640, 'lng' => 47.0595],
    'shirvan' => ['az' => 'Şirvan', 'en' => 'Shirvan', 'ru' => 'Ширван', 'lat' => 39.9317, 'lng' => 48.9206],
    'lankaran' => ['az' => 'Lənkəran', 'en' => 'Lankaran', 'ru' => 'Ленкорань', 'lat' => 38.7536, 'lng' => 48.8512],
    'shaki' => ['az' => 'Şəki', 'en' => 'Shaki', 'ru' => 'Шеки', 'lat' => 41.1919, 'lng' => 47.1706],
    'yevlakh' => ['az' => 'Yevlax', 'en' => 'Yevlakh', 'ru' => 'Евлах', 'lat' => 40.6172, 'lng' => 47.1500],
    'naftalan' => ['az' => 'Naftalan', 'en' => 'Naftalan', 'ru' => 'Нафталан', 'lat' => 40.5067, 'lng' => 46.8250],
    'nakhchivan' => ['az' => 'Naxçıvan', 'en' => 'Nakhchivan', 'ru' => 'Нахчыван', 'lat' => 39.2089, 'lng' => 45.4122],
    'khankendi' => ['az' => 'Xankəndi', 'en' => 'Khankendi', 'ru' => 'Ханкенди', 'lat' => 39.8153, 'lng' => 46.7519],
    'shusha' => ['az' => 'Şuşa', 'en' => 'Shusha', 'ru' => 'Шуша', 'lat' => 39.7583, 'lng' => 46.7508],

    // Districts (rayons), by their administrative centre.
    'absheron' => ['az' => 'Abşeron', 'en' => 'Absheron', 'ru' => 'Абшерон', 'lat' => 40.4481, 'lng' => 49.7553],
    'aghjabadi' => ['az' => 'Ağcabədi', 'en' => 'Aghjabadi', 'ru' => 'Агджабеди', 'lat' => 40.0528, 'lng' => 47.4594],
    'aghdam' => ['az' => 'Ağdam', 'en' => 'Aghdam', 'ru' => 'Агдам', 'lat' => 39.9911, 'lng' => 46.9297],
    'agdash' => ['az' => 'Ağdaş', 'en' => 'Agdash', 'ru' => 'Агдаш', 'lat' => 40.6469, 'lng' => 47.4761],
    'agstafa' => ['az' => 'Ağstafa', 'en' => 'Agstafa', 'ru' => 'Агстафа', 'lat' => 41.1189, 'lng' => 45.4539],
    'agsu' => ['az' => 'Ağsu', 'en' => 'Agsu', 'ru' => 'Агсу', 'lat' => 40.5703, 'lng' => 48.4000],
    'astara' => ['az' => 'Astara', 'en' => 'Astara', 'ru' => 'Астара', 'lat' => 38.4561, 'lng' => 48.8750],
    'babek' => ['az' => 'Babək', 'en' => 'Babek', 'ru' => 'Бабек', 'lat' => 39.1500, 'lng' => 45.4500],
    'balakan' => ['az' => 'Balakən', 'en' => 'Balakan', 'ru' => 'Балакен', 'lat' => 41.7261, 'lng' => 46.4072],
    'barda' => ['az' => 'Bərdə', 'en' => 'Barda', 'ru' => 'Барда', 'lat' => 40.3744, 'lng' => 47.1264],
    'beylagan' => ['az' => 'Beyləqan', 'en' => 'Beylagan', 'ru' => 'Бейлаган', 'lat' => 39.7756, 'lng' => 47.6186],
    'bilasuvar' => ['az' => 'Biləsuvar', 'en' => 'Bilasuvar', 'ru' => 'Билясувар', 'lat' => 39.4583, 'lng' => 48.5450],
    'jabrayil' => ['az' => 'Cəbrayıl', 'en' => 'Jabrayil', 'ru' => 'Джебраил', 'lat' => 39.3997, 'lng' => 47.0264],
    'jalilabad' => ['az' => 'Cəlilabad', 'en' => 'Jalilabad', 'ru' => 'Джалилабад', 'lat' => 39.2089, 'lng' => 48.4981],
    'julfa' => ['az' => 'Culfa', 'en' => 'Julfa', 'ru' => 'Джульфа', 'lat' => 38.9558, 'lng' => 45.6308],
    'dashkasan' => ['az' => 'Daşkəsən', 'en' => 'Dashkasan', 'ru' => 'Дашкесан', 'lat' => 40.5203, 'lng' => 46.0778],
    'fuzuli' => ['az' => 'Füzuli', 'en' => 'Fuzuli', 'ru' => 'Физули', 'lat' => 39.6003, 'lng' => 47.1453],
    'gadabay' => ['az' => 'Gədəbəy', 'en' => 'Gadabay', 'ru' => 'Гедабек', 'lat' => 40.5700, 'lng' => 45.8106],
    'goranboy' => ['az' => 'Goranboy', 'en' => 'Goranboy', 'ru' => 'Геранбой', 'lat' => 40.6103, 'lng' => 46.7897],
    'goychay' => ['az' => 'Göyçay', 'en' => 'Goychay', 'ru' => 'Гёйчай', 'lat' => 40.6531, 'lng' => 47.7406],
    'goygol' => ['az' => 'Göygöl', 'en' => 'Goygol', 'ru' => 'Гёйгёль', 'lat' => 40.5856, 'lng' => 46.3189],
    'hajigabul' => ['az' => 'Hacıqabul', 'en' => 'Hajigabul', 'ru' => 'Гаджигабул', 'lat' => 40.0394, 'lng' => 48.9203],
    'imishli' => ['az' => 'İmişli', 'en' => 'Imishli', 'ru' => 'Имишли', 'lat' => 39.8697, 'lng' => 48.0600],
    'ismayilli' => ['az' => 'İsmayıllı', 'en' => 'Ismayilli', 'ru' => 'Исмаиллы', 'lat' => 40.7872, 'lng' => 48.1519],
    'kalbajar' => ['az' => 'Kəlbəcər', 'en' => 'Kalbajar', 'ru' => 'Кельбаджар', 'lat' => 40.1017, 'lng' => 46.0381],
    'kangarli' => ['az' => 'Kəngərli', 'en' => 'Kangarli', 'ru' => 'Кенгерли', 'lat' => 39.3900, 'lng' => 45.1600],
    'kurdamir' => ['az' => 'Kürdəmir', 'en' => 'Kurdamir', 'ru' => 'Кюрдамир', 'lat' => 40.3453, 'lng' => 48.1508],
    'lachin' => ['az' => 'Laçın', 'en' => 'Lachin', 'ru' => 'Лачин', 'lat' => 39.6397, 'lng' => 46.5469],
    'lerik' => ['az' => 'Lerik', 'en' => 'Lerik', 'ru' => 'Лерик', 'lat' => 38.7739, 'lng' => 48.4150],
    'masalli' => ['az' => 'Masallı', 'en' => 'Masalli', 'ru' => 'Масаллы', 'lat' => 39.0342, 'lng' => 48.6656],
    'neftchala' => ['az' => 'Neftçala', 'en' => 'Neftchala', 'ru' => 'Нефтчала', 'lat' => 39.3767, 'lng' => 49.2469],
    'oghuz' => ['az' => 'Oğuz', 'en' => 'Oghuz', 'ru' => 'Огуз', 'lat' => 41.0708, 'lng' => 47.4653],
    'ordubad' => ['az' => 'Ordubad', 'en' => 'Ordubad', 'ru' => 'Ордубад', 'lat' => 38.9081, 'lng' => 46.0278],
    'gabala' => ['az' => 'Qəbələ', 'en' => 'Gabala', 'ru' => 'Габала', 'lat' => 40.9814, 'lng' => 47.8458],
    'gakh' => ['az' => 'Qax', 'en' => 'Gakh', 'ru' => 'Гах', 'lat' => 41.4225, 'lng' => 46.9242],
    'gazakh' => ['az' => 'Qazax', 'en' => 'Gazakh', 'ru' => 'Газах', 'lat' => 41.0933, 'lng' => 45.3661],
    'gobustan' => ['az' => 'Qobustan', 'en' => 'Gobustan', 'ru' => 'Гобустан', 'lat' => 40.5328, 'lng' => 48.9275],
    'guba' => ['az' => 'Quba', 'en' => 'Guba', 'ru' => 'Губа', 'lat' => 41.3611, 'lng' => 48.5136],
    'gubadli' => ['az' => 'Qubadlı', 'en' => 'Gubadli', 'ru' => 'Губадлы', 'lat' => 39.3444, 'lng' => 46.5794],
    'gusar' => ['az' => 'Qusar', 'en' => 'Gusar', 'ru' => 'Гусар', 'lat' => 41.4275, 'lng' => 48.4353],
    'saatli' => ['az' => 'Saatlı', 'en' => 'Saatli', 'ru' => 'Саатлы', 'lat' => 39.9322, 'lng' => 48.3689],
    'sabirabad' => ['az' => 'Sabirabad', 'en' => 'Sabirabad', 'ru' => 'Сабирабад', 'lat' => 40.0053, 'lng' => 48.4772],
    'sadarak' => ['az' => 'Sədərək', 'en' => 'Sadarak', 'ru' => 'Садарак', 'lat' => 39.7100, 'lng' => 44.8800],
    'salyan' => ['az' => 'Salyan', 'en' => 'Salyan', 'ru' => 'Сальян', 'lat' => 39.5961, 'lng' => 48.9847],
    'samukh' => ['az' => 'Samux', 'en' => 'Samukh', 'ru' => 'Самух', 'lat' => 40.7700, 'lng' => 46.4100],
    'siyazan' => ['az' => 'Siyəzən', 'en' => 'Siyazan', 'ru' => 'Сиазань', 'lat' => 41.0783, 'lng' => 49.1119],
    'shabran' => ['az' => 'Şabran', 'en' => 'Shabran', 'ru' => 'Шабран', 'lat' => 41.2167, 'lng' => 48.8583],
    'shahbuz' => ['az' => 'Şahbuz', 'en' => 'Shahbuz', 'ru' => 'Шахбуз', 'lat' => 39.4072, 'lng' => 45.5739],
    'shamakhi' => ['az' => 'Şamaxı', 'en' => 'Shamakhi', 'ru' => 'Шемаха', 'lat' => 40.6303, 'lng' => 48.6414],
    'shamkir' => ['az' => 'Şəmkir', 'en' => 'Shamkir', 'ru' => 'Шамкир', 'lat' => 40.8297, 'lng' => 46.0178],
    'sharur' => ['az' => 'Şərur', 'en' => 'Sharur', 'ru' => 'Шарур', 'lat' => 39.5536, 'lng' => 44.9847],
    'tartar' => ['az' => 'Tərtər', 'en' => 'Tartar', 'ru' => 'Тертер', 'lat' => 40.3450, 'lng' => 46.9328],
    'tovuz' => ['az' => 'Tovuz', 'en' => 'Tovuz', 'ru' => 'Товуз', 'lat' => 40.9922, 'lng' => 45.6286],
    'ujar' => ['az' => 'Ucar', 'en' => 'Ujar', 'ru' => 'Уджар', 'lat' => 40.5186, 'lng' => 47.6542],
    'khachmaz' => ['az' => 'Xaçmaz', 'en' => 'Khachmaz', 'ru' => 'Хачмаз', 'lat' => 41.4631, 'lng' => 48.8061],
    'khizi' => ['az' => 'Xızı', 'en' => 'Khizi', 'ru' => 'Хызы', 'lat' => 40.9108, 'lng' => 49.0736],
    'khojaly' => ['az' => 'Xocalı', 'en' => 'Khojaly', 'ru' => 'Ходжалы', 'lat' => 39.9133, 'lng' => 46.7942],
    'khojavend' => ['az' => 'Xocavənd', 'en' => 'Khojavend', 'ru' => 'Ходжавенд', 'lat' => 39.7925, 'lng' => 47.1119],
    'yardimli' => ['az' => 'Yardımlı', 'en' => 'Yardimli', 'ru' => 'Ярдымлы', 'lat' => 38.9058, 'lng' => 48.2400],
    'zangilan' => ['az' => 'Zəngilan', 'en' => 'Zangilan', 'ru' => 'Зангилан', 'lat' => 39.0850, 'lng' => 46.6525],
    'zagatala' => ['az' => 'Zaqatala', 'en' => 'Zagatala', 'ru' => 'Закатала', 'lat' => 41.6336, 'lng' => 46.6433],
    'zardab' => ['az' => 'Zərdab', 'en' => 'Zardab', 'ru' => 'Зардаб', 'lat' => 40.2183, 'lng' => 47.7083],
];
