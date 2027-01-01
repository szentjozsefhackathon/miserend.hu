import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {EventViewerDialogComponent} from '../event-viewer-dialog/event-viewer-dialog.component';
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
import {MassUtil} from '../../util/mass-util';

/**
 * Kiürített mező mentése a szerkesztőből: az utolsó kivett alkalom, a saját helyszín,
 * a hossz (2 óráról vissza az alapértelmezett 1-re) és az utolsó kézi kizárt időszak.
 *
 * A szerver mentése és a javaslat elfogadása csak a kapott kulcsokat írja: a kifejezett
 * null töröl, a hiányzó kulcs nem nyúl a mezőhöz (l. MassClearedFieldsTest.php). A
 * naptár eddig a kiürített mezőt kihagyta a kérésből, így a régi érték maradt. Itt a
 * valódi kérést nézzük, ahogy a HttpClient elküldi: a mentés gombét és a javaslatét.
 */

const KIURITHETO = ['duration', 'exdate', 'manualExperiod', 'locationLat', 'locationLon', 'locationName'];

const LISTABOL = 'a mise-listából';
const NAPTARBOL = 'a naptárból';

const templom: Church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []};

const idoszak: GeneratedPeriod = {
  id: 5, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2027-01-01', endDate: '2027-12-31', color: '#ccc',
};

/** A szerver alakja (`CalModel::toArray`): minden oszlop kulcsa ott van, a NULL is. */
function taroltMise(mezok: Partial<Mass> = {}): Mass {
  return {
    id: 42, churchId: 1, externalCalendarId: null, periodId: 10, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '2027-01-01T10:00:00', duration: {hours: 2},
    rrule: {dtstart: '2027-01-01T10:00:00', until: '2027-12-31', freq: 'weekly', byweekday: [Day.SU]},
    experiod: null, manualExperiod: [13], exdate: ['2027-03-14T10:00:00'], lang: 'hu', comment: '',
    locationLat: 46.18, locationLon: 20.03, locationName: 'Röszkei puszta', imported: false,
    ...mezok,
  } as Mass;
}

/**
 * A felhasználó módosításai, ahogy a dialógus a modellbe írja őket
 * (`AddFullEventDialogComponent`).
 */
const esetek: [string, (esemeny: DialogEvent) => void, string[]][] = [
  // removeExceptionDate(): az utolsó törlése után null
  ['az utolsó kivett alkalom törlése', e => { e.exdate = null; }, ['exdate']],
  // onElteroHelyszinValtozott(): a jelölő kikapcsolása mindhármat törli
  ['a saját helyszín kikapcsolása', e => {
    e.locationLat = null;
    e.locationLon = null;
    e.locationName = null;
  }, ['locationLat', 'locationLon', 'locationName']],
  // az órák mezője (ngModel)
  ['a hossz 2 óráról vissza 1-re', e => { e.duration.hours = 1; }, ['duration']],
  // experiodCtr: az üres választás null
  ['az utolsó kézi kizárt időszak törlése', e => { e.manualExperiod = null; }, ['manualExperiod']],
];

describe('mentés: kiürített mező', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;
  let http: HttpTestingController;

  beforeEach(async () => {
    const periodService = jasmine.createSpyObj(
      'PeriodService',
      ['getPeriodNameById', 'getGeneratedPeriodsByPeriodId', 'getPeriodById', 'getSpecialPeriodType',
        'getCurrentGeneratedPeriodByPeriodId', 'isEasterPeriod', 'isChristmasPeriod'],
      {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([])},
    );
    periodService.getGeneratedPeriodsByPeriodId.and.returnValue([]);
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
        {provide: MatSnackBarService, useValue: jasmine.createSpyObj('MatSnackBarService', ['error', 'success'])},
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
  });

  /**
   * Egy meglévő mise szerkesztése: megnyitás, a felhasználó módosítása, „Mentés".
   * Két helyről nyílik: a mise-lista „Szerkesztés"-éből (másolatot szerkeszt) és a
   * naptárban a misére kattintva, „Az összes ismétlődés szerkesztése" gombbal (a
   * tárolt misét szerkeszti).
   */
  function szerkeszt(honnan: string, modositas: (esemeny: DialogEvent) => void): void {
    const mise = taroltMise();
    component.masses = new Map([[mise.id, mise]]);
    spyOn(component.dialog, 'open').and.callFake(((komponens: unknown, beallitas: {data: {event: DialogEvent}}) => {
      if (komponens === EventViewerDialogComponent) {
        return {afterClosed: () => of(DialogResponse.EVENT_VIEWER_EDIT_ALL)};
      }
      modositas(beallitas.data.event);
      return {afterClosed: () => of(DialogResponse.SAVE)};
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
      for (const [nev, modositas, kulcsok] of esetek) {

        it(`${nev}: a mentés kifejezett null-t küld`, () => {
          szerkeszt(honnan, modositas);

          component.onSaveCalendar();

          const mise = kuldott('masses/1').masses[0];
          for (const kulcs of kulcsok) {
            expect(kulcs in mise).withContext(kulcs).toBeTrue();
            expect(mise[kulcs]).withContext(kulcs).toBeNull();
          }
          // A többi kiüríthető mező a régi értékével megy.
          for (const kulcs of KIURITHETO.filter(k => !kulcsok.includes(k))) {
            expect(mise[kulcs]).withContext(kulcs).toEqual((taroltMise() as any)[kulcs]);
          }
        });

        it(`${nev}: a javaslat is null-lal hozza`, () => {
          szerkeszt(honnan, modositas);

          component.onSendToApprove();

          const javaslat = kuldott('suggestions/church/1').suggestions[0];
          expect(javaslat.massState).toBe('MODIFIED');
          for (const kulcs of kulcsok) {
            expect(kulcs in javaslat.changes).withContext(kulcs).toBeTrue();
            expect(javaslat.changes[kulcs]).withContext(kulcs).toBeNull();
          }
        });
      }
    });
  }
});

describe('MassUtil.createMass: kiüríthető mezők', () => {

  /** Ahogy a szerkesztő változtatás nélkül menti: megnyitás, majd „Mentés". */
  function korbe(mise: Mass): Mass {
    const esemeny = MassUtil.massToDialogEvent(mise);
    esemeny.period = idoszak;
    return MassUtil.createMass(MassUtil.createEventByType(esemeny, mise.id, null), esemeny, templom, mise.id);
  }

  /** A változatlan mezőt nem látjuk változásnak, különben fantom-javaslat lenne belőle (#352). */
  it('a változatlan mise a tárolt értékeket küldi vissza', () => {
    const uresen = taroltMise({
      duration: null, exdate: null, manualExperiod: null, locationLat: null, locationLon: null, locationName: null,
    });

    for (const mise of [taroltMise(), uresen]) {
      const visszakuldott = korbe(mise) as any;
      for (const kulcs of KIURITHETO) {
        expect(visszakuldott[kulcs]).withContext(kulcs).toEqual((mise as any)[kulcs]);
      }
    }
  });

  /** Új misénél a hiányzó kulcs is NULL lesz; az üres kulcs csak a javaslat levelét zajosítaná. */
  it('új misénél nem küld üres kulcsot', () => {
    const esemeny = MassUtil.massToDialogEvent(taroltMise({
      id: -1, duration: null, exdate: null, manualExperiod: null, locationLat: null, locationLon: null, locationName: null,
    }));
    esemeny.period = idoszak;

    const uj = MassUtil.createMass(MassUtil.createEventByType(esemeny, -1, null), esemeny, templom, -1);

    for (const kulcs of KIURITHETO) {
      expect(kulcs in uj).withContext(kulcs).toBeFalse();
    }
  });
});
