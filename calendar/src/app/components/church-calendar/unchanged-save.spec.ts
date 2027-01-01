import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {EventViewerDialogComponent} from '../event-viewer-dialog/event-viewer-dialog.component';
import {AddFullEventDialogComponent} from '../add-full-event-dialog/add-full-event-dialog.component';
import {PeriodService} from '../../services/period.service';
import {SpinnerService} from '../../services/spinner.service';
import {MatSnackBarService} from '../../services/mat-snack-bar.service';
import {UserService} from '../../services/user.service';
import {EditConfirmationService} from '../../services/edit-confirmation.service';
import {Church} from '../../model/church';
import {Mass} from '../../model/mass';
import {DialogEvent} from '../../model/dialog-event';
import {GeneratedPeriod} from '../../model/generated-period';
import {Rite} from '../../enum/rites';
import {Day} from '../../enum/day';
import {DialogResponse} from '../../enum/dialog-response';
import {SuggestionUtil} from '../../util/suggestion-util';

/**
 * #1027: változtatás nélküli mentésből nem lehet javaslat (#352), üres javaslat pedig
 * soha nem mehet ki.
 *
 * A szerverről jött mise (`CalModel::toArray`) minden oszlop kulcsát hozza, a NULL-t is,
 * és a származtatott `imported`-et. A szerkesztő (`MassUtil.createMass`) az
 * `externalCalendarId`, az `experiod` és az `imported` kulcsot nem adja vissza, így ezek a
 * kérésből is kimaradnak, a szerver pedig a hiányzó kulcsú mezőhöz nem nyúl. A diff mégis
 * változásnak vette őket: a védelem sosem fogott, a kizárás-lépések lefutottak, és
 * `{"periodId":10,"massId":42,"massState":"MODIFIED","changes":{}}` ment ki.
 */

const LISTABOL = 'a mise-listából';
const NAPTARBOL = 'a naptárból';

/** A szerkesztett mise időszaka: 2-es súlyú, tehát a kisebb súlyúak miséiből kizárja magát. */
const IDOSZAK = 10;
/** Kisebb súlyú időszak. */
const ALAP_IDOSZAK = 11;

const templom: Church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []};

const idoszak: GeneratedPeriod = {
  id: 5, periodId: IDOSZAK, name: 'Nyári időszak', weight: 2, startDate: '2027-01-01', endDate: '2027-12-31', color: '#ccc',
};

/** A szerver alakja (`CalModel::toArray`): minden oszlop kulcsa ott van, a NULL is. */
function taroltMise(mezok: Partial<Mass> = {}): Mass {
  return {
    id: 42, churchId: 1, externalCalendarId: null, periodId: IDOSZAK, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '2027-01-01T10:00:00', duration: {hours: 2},
    rrule: {dtstart: '2027-01-01T10:00:00', until: '2027-12-31', freq: 'weekly', byweekday: [Day.SU]},
    experiod: [7], manualExperiod: [13], exdate: ['2027-03-14T10:00:00'], lang: 'hu', comment: '',
    locationLat: 46.18, locationLon: 20.03, locationName: 'Röszkei puszta', imported: false,
    ...mezok,
  } as Mass;
}

/** Ugyanez kitöltetlen mezőkkel, ahogy a legtöbb mise áll az adatbázisban. */
function uresMise(): Mass {
  return taroltMise({
    duration: null, experiod: null, manualExperiod: null, exdate: null,
    locationLat: null, locationLon: null, locationName: null,
  });
}

const valtozatok: [string, () => Mass][] = [
  ['kitöltött mezőkkel', taroltMise],
  ['üres mezőkkel', uresMise],
];

describe('változtatás nélküli mentés (#1027)', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;
  let http: HttpTestingController;
  let snackBar: jasmine.SpyObj<MatSnackBarService>;

  beforeEach(async () => {
    const periodService = jasmine.createSpyObj(
      'PeriodService',
      ['getPeriodNameById', 'getPeriodNamesByIds', 'getGeneratedPeriodsByPeriodId', 'getGeneratedPeriodsByPeriodIds',
        'getPeriodById', 'getSpecialPeriodType', 'getCurrentGeneratedPeriodByPeriodId', 'isEasterPeriod',
        'isChristmasPeriod'],
      {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([])},
    );
    periodService.getGeneratedPeriodsByPeriodId.and.returnValue([]);
    periodService.getGeneratedPeriodsByPeriodIds.and.returnValue([]);
    periodService.getPeriodById.and.callFake((id: number) => ({id, weight: id === IDOSZAK ? 2 : 1, name: 'p' + id}));
    periodService.getCurrentGeneratedPeriodByPeriodId.and.returnValue(idoszak);
    periodService.getSpecialPeriodType.and.returnValue(null);
    // Van húsvéti és karácsonyi mise: a mentés nem kérdez vissza.
    periodService.isEasterPeriod.and.returnValue(true);
    periodService.isChristmasPeriod.and.returnValue(true);

    await TestBed.configureTestingModule({
      imports: [ChurchCalendarComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideTranslateService(),
        SpinnerService,
        {provide: PeriodService, useValue: periodService},
        {provide: MatSnackBarService, useValue: jasmine.createSpyObj('MatSnackBarService', ['error', 'success', 'warning'])},
        {provide: UserService, useValue: (() => {
          const spy = jasmine.createSpyObj('UserService', ['loadUser']);
          spy.loadUser.and.returnValue(of({uid: 0, name: '*vendeg*'}));
          return spy;
        })()},
        {provide: EditConfirmationService, useValue: jasmine.createSpyObj('EditConfirmationService', ['isConfirmed', 'confirm', 'getMessage'])},
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(ChurchCalendarComponent);
    component = fixture.componentInstance;
    component.currentChurch = templom;
    component.masses = new Map();
    fixture.detectChanges();
    http = TestBed.inject(HttpTestingController);
    snackBar = TestBed.inject(MatSnackBarService) as jasmine.SpyObj<MatSnackBarService>;
  });

  /**
   * Egy meglévő mise szerkesztése: megnyitás, a felhasználó módosítása (vagy semmi), „Mentés".
   * A mise-lista „Szerkesztés"-e másolatot szerkeszt; a naptárban a misére kattintva, „Az
   * összes ismétlődés szerkesztése" gombbal a dialógus a tárolt misét kapja (#1026).
   */
  function szerkeszt(honnan: string, mise: Mass, modositas: (esemeny: DialogEvent) => void = () => {}): void {
    component.masses.set(mise.id, mise);
    spyOn(component.dialog, 'open').and.callFake(((komponens: unknown, beallitas: {data: {event: DialogEvent}}) => {
      if (komponens === EventViewerDialogComponent) {
        return {afterClosed: () => of(DialogResponse.EVENT_VIEWER_EDIT_ALL)};
      }
      if (komponens === AddFullEventDialogComponent) {
        modositas(beallitas.data.event);
        return {afterClosed: () => of(DialogResponse.SAVE)};
      }
      // a kizárásról tájékoztató ablak
      return {afterClosed: () => of(undefined)};
    }) as any);

    if (honnan === LISTABOL) {
      component.openMassFromList(mise);
    } else {
      component.selectedMassId = mise.id;
      component.openEventViewerDialog();
    }
  }

  /** @return a kérés törzse, ahogy a hálózatra megy */
  function kuldott(utvonal: string): any {
    const keres = http.expectOne(r => r.method === 'POST' && r.url.endsWith(utvonal));
    return JSON.parse(keres.request.serializeBody() as string);
  }

  for (const honnan of [LISTABOL, NAPTARBOL]) {
    describe(honnan, () => {
      for (const [nev, mise] of valtozatok) {

        it(`${nev}: a mentés után nincs függő változás`, () => {
          szerkeszt(honnan, mise());

          expect(component.changes.size).toBe(0);
          expect(component.hasUnsavedChanges).toBeFalse();
        });

        it(`${nev}: a beküldés nem küld üres javaslatot`, () => {
          szerkeszt(honnan, mise());

          component.onSendToApprove();

          http.expectNone(r => r.url.endsWith('suggestions/church/1'));
          expect(snackBar.error).toHaveBeenCalledWith('Üres javaslatot nem lehet beküldeni.');
        });
      }
    });
  }

  /**
   * A #352 védelme a kizárás-lépések előtt áll. Ha nem fog, a kisebb súlyú időszak miséjébe
   * is beírja a szerkesztett mise időszakát, és arról a miséről valódi javaslat megy ki,
   * pedig a felhasználó hozzá sem nyúlt.
   */
  it('a kizárás-lépések sem futnak le: a másik mise érintetlen marad', () => {
    const masik = taroltMise({id: 43, periodId: ALAP_IDOSZAK, experiod: null, startDate: '2027-01-01T08:00:00'});
    component.masses.set(masik.id, masik);

    szerkeszt(LISTABOL, taroltMise());

    expect(component.changes.has(masik.id)).toBeFalse();
    expect(component.changes.size).toBe(0);
  });

  describe('a valódi változás továbbra is kimegy', () => {

    it('a hossz 2 óráról 3-ra: csak ez a kulcs megy a javaslatban', () => {
      szerkeszt(LISTABOL, taroltMise(), e => { e.duration.hours = 3; });

      component.onSendToApprove();

      expect(kuldott('suggestions/church/1').suggestions).toEqual([
        {periodId: IDOSZAK, massId: 42, massState: 'MODIFIED', changes: {duration: {hours: 3}}},
      ]);
    });

    /** #1022: a kiürített mező kifejezett null, ez változás. */
    it('az utolsó kivett alkalom törlése: null megy a javaslatban', () => {
      szerkeszt(LISTABOL, taroltMise(), e => { e.exdate = null; });

      component.onSendToApprove();

      expect(kuldott('suggestions/church/1').suggestions).toEqual([
        {periodId: IDOSZAK, massId: 42, massState: 'MODIFIED', changes: {exdate: null}},
      ]);
    });

    /**
     * A naptárból megnyitva a dialógus a tárolt mise hossz-objektumát és kivett alkalmainak
     * tömbjét helyben írja (#1026). A védelem a megnyitáskori állapottal vet össze, különben
     * a módosítást változatlannak látná, és a közvetlen mentés is elvesztené.
     */
    it('a naptárból, helyben átírt hossz: a közvetlen mentés elküldi', () => {
      szerkeszt(NAPTARBOL, taroltMise(), e => { e.duration.hours = 3; });

      component.onSaveCalendar();

      const mise = kuldott('masses/1').masses[0];
      expect(mise.id).toBe(42);
      expect(mise.duration).toEqual({hours: 3});
    });

    it('a naptárból, a meglévő listához adott kivett alkalom: a közvetlen mentés elküldi', () => {
      szerkeszt(NAPTARBOL, taroltMise(), e => { e.exdate!.push('2027-03-21T10:00:00'); });

      component.onSaveCalendar();

      const mise = kuldott('masses/1').masses[0];
      expect(mise.id).toBe(42);
      expect(mise.exdate).toEqual(['2027-03-14T10:00:00', '2027-03-21T10:00:00']);
    });
  });
});

describe('SuggestionUtil: a szerver alakú mise összevetése (#1027)', () => {

  /** A szerkesztő kimenete változatlan mentésnél: a szerver-oldali kulcsok nélkül. */
  function szerkesztoKimenete(mise: Mass): Mass {
    const {externalCalendarId, experiod, imported, ...tobbi} = mise as any;
    return tobbi as Mass;
  }

  it('a szerkesztő által vissza nem adott kulcs nem változás', () => {
    for (const mise of [taroltMise(), uresMise()]) {
      expect(SuggestionUtil.isMassUnchanged(mise, szerkesztoKimenete(mise))).toBeTrue();
      expect(SuggestionUtil.generateSuggestions(
        new Map([[mise.id, mise]]), new Map([[mise.id, szerkesztoKimenete(mise)]]), [],
      )).toEqual([]);
    }
  });

  /** Az undefined értékű kulcs a JSON-ból kimarad: akkor sem változás, ha az eredetiben nincs ilyen kulcs. */
  it('az undefined értékű kulcsból nem lesz üres MODIFIED javaslat', () => {
    const eredeti = szerkesztoKimenete(taroltMise());
    const kimenet = {...eredeti, experiod: undefined} as Mass;

    expect(SuggestionUtil.generateSuggestions(new Map([[42, eredeti]]), new Map([[42, kimenet]]), [])).toEqual([]);
  });

  it('a kifejezett null változás (#1022)', () => {
    const mise = taroltMise();
    const kimenet = {...szerkesztoKimenete(mise), exdate: null, locationLat: null} as Mass;

    expect(SuggestionUtil.isMassUnchanged(mise, kimenet)).toBeFalse();
    expect(SuggestionUtil.generateSuggestions(new Map([[mise.id, mise]]), new Map([[mise.id, kimenet]]), [])[0].changes)
      .toEqual({exdate: null, locationLat: null});
  });

  it('a szerver-oldali kulcs valódi új értéke változás', () => {
    const mise = taroltMise();
    const kimenet = {...szerkesztoKimenete(mise), experiod: [7, 8]} as Mass;

    expect(SuggestionUtil.generateSuggestions(new Map([[mise.id, mise]]), new Map([[mise.id, kimenet]]), [])[0].changes)
      .toEqual({experiod: [7, 8]});
  });
});
