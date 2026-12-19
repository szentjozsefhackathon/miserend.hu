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

/**
 * #ISSUE: a mise-lista „Másolás" gombja új misét hoz létre, akkor is, ha a felhasználó
 * előtte egy másik misét nyitott meg.
 *
 * A szerkesztő mentése a `selectedMassId`-ből dönti el, melyik misét írja. A naptárbeli
 * kattintás és a lista „Szerkesztés"-e beállítja, a „Másolás" nem törölte: a másolat a
 * korábban megnyitott mise azonosítóját kapta, a mentés azt a misét írta felül, új mise
 * nem lett. Itt a valódi kérést nézzük, ahogy a HttpClient elküldi.
 */

const templom: Church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []};

const idoszak: GeneratedPeriod = {
  id: 5, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2027-01-01', endDate: '2027-12-31', color: '#ccc',
};

/** „A": vasárnapi mise a szerver alakjában (`CalModel::toArray`). Ezt nyitja meg a felhasználó. */
function miseA(): Mass {
  return {
    id: 42, churchId: 1, externalCalendarId: null, periodId: 10, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '2027-01-01T10:00:00', duration: {hours: 2},
    rrule: {dtstart: '2027-01-01T10:00:00', until: '2027-12-31', freq: 'weekly', byweekday: [Day.SU]},
    experiod: null, manualExperiod: null, exdate: null, lang: 'hu', comment: '',
    locationLat: null, locationLon: null, locationName: null, imported: false,
  } as Mass;
}

/** „B": szombat esti mise. Ezt másolja. */
function miseB(): Mass {
  return {
    ...miseA(), id: 43, title: 'Előesti szentmise', startDate: '2027-01-01T18:00:00', duration: {hours: 1},
    rrule: {dtstart: '2027-01-01T18:00:00', until: '2027-12-31', freq: 'weekly', byweekday: [Day.SA]},
  } as Mass;
}

/** Az A megnyitása és a dialógusok válasza. */
interface Elozmeny {
  nev: string;
  naptarbol: boolean;
  /** Az eseménynéző gombja; undefined: bezárta. */
  nezo?: DialogResponse;
  /** Az A szerkesztője „Mentés"-sel zárul, új megjegyzéssel; különben „Mégsem". */
  mentve: boolean;
}

const listabolMegsem: Elozmeny = {nev: 'a mise-listából megnyitja, „Mégsem"', naptarbol: false, mentve: false};

const elozmenyek: Elozmeny[] = [
  listabolMegsem,
  {nev: 'a mise-listából megnyitja és menti', naptarbol: false, mentve: true},
  {nev: 'a naptárban rákattint, az eseménynézőt bezárja', naptarbol: true, mentve: false},
  {nev: 'a naptárból „Az összes ismétlődés szerkesztése", „Mégsem"', naptarbol: true,
    nezo: DialogResponse.EVENT_VIEWER_EDIT_ALL, mentve: false},
  {nev: 'a naptárból „Az összes ismétlődés szerkesztése", menti', naptarbol: true,
    nezo: DialogResponse.EVENT_VIEWER_EDIT_ALL, mentve: true},
];

describe('#ISSUE: a „Másolás" új misét hoz létre, a korábban megnyitott mise érintetlen', () => {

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

    component.masses = new Map([[42, miseA()], [43, miseB()]]);
  });

  /**
   * A dialógusok. A szerkesztő címe dönti el, melyik nyílt meg: „EDIT_MASS" az A-é,
   * „COPY_NEW_MASS" a másolaté. A másolatot változtatás nélkül menti.
   */
  function dialogusok(elozmeny: Elozmeny): void {
    spyOn(component.dialog, 'open').and.callFake(((komponens: unknown, beallitas: {data: {title?: string, event?: DialogEvent}}) => {
      if (komponens === EventViewerDialogComponent) {
        return {afterClosed: () => of(elozmeny.nezo)};
      }
      if (komponens === AddFullEventDialogComponent && beallitas.data.title === 'EDIT_MASS') {
        if (elozmeny.mentve) {
          beallitas.data.event!.comment = 'Diákmise';
        }
        return {afterClosed: () => of(elozmeny.mentve ? DialogResponse.SAVE : undefined)};
      }
      if (komponens === AddFullEventDialogComponent && beallitas.data.title === 'COPY_NEW_MASS') {
        return {afterClosed: () => of(DialogResponse.SAVE)};
      }
      return {afterClosed: () => of(undefined)};
    }) as any);
  }

  /** Az A megnyitása: a lista „Szerkesztés"-e, vagy kattintás a naptárban (a FullCalendar `eventClick`-je). */
  function megnyitA(elozmeny: Elozmeny): void {
    if (elozmeny.naptarbol) {
      component.calendarOptions!.eventClick!({event: {extendedProps: {massId: 42}, startStr: '2027-03-21T10:00:00'}} as any);
    } else {
      component.openMassFromList(miseA());
    }
  }

  /** @return a kérés törzse, ahogy a hálózatra megy */
  function kuldott(utvonal: string): any {
    const keres = http.expectOne(r => r.method === 'POST' && r.url.endsWith(utvonal));
    return JSON.parse(keres.request.serializeBody() as string);
  }

  for (const elozmeny of elozmenyek) {
    it(`A-t ${elozmeny.nev}, majd B „Másolás", mentés: B másolata új mise, A-ból ${elozmeny.mentve ? 'csak a saját módosítása megy el' : 'semmi nem megy el'}`, () => {
      dialogusok(elozmeny);
      megnyitA(elozmeny);

      component.openCopyMassDialog(miseB());
      component.onSaveCalendar();

      const keres = kuldott('masses/1');
      const misek: any[] = keres.masses;

      const masolat = misek.filter(m => m.id < 0);
      expect(masolat.length).withContext('új, ideiglenes azonosítójú mise').toBe(1);
      expect(masolat[0]?.title).toBe('Előesti szentmise');
      expect(masolat[0]?.startDate).toBe('2027-01-01T18:00:00');
      expect(masolat[0]?.rrule?.byweekday).toEqual([Day.SA]);

      expect(misek.some(m => m.id === 43)).withContext('B nem változik').toBeFalse();

      const a = misek.find(m => m.id === 42);
      if (elozmeny.mentve) {
        expect(a?.title).toBe('Szentmise');
        expect(a?.startDate).toBe('2027-01-01T10:00:00');
        expect(a?.rrule?.byweekday).toEqual([Day.SU]);
        expect(a?.comment).toBe('Diákmise');
      } else {
        expect(a).withContext('A nem változott, nem is megy el').toBeUndefined();
      }
      expect(misek.length).toBe(elozmeny.mentve ? 2 : 1);
      expect(keres.deletedMasses).toEqual([]);
    });
  }

  /**
   * Ugyanannak a sornak a „Szerkesztés"-e, majd a „Másolás"-a. A régi kijelöléssel a #352
   * változatlanság-védelme A-val vetette össze a másolatot: a változtatás nélküli másolat
   * A módosításaként ment el, vagy ahol a védelem fog, el is veszett.
   */
  it('A-t megnyitja, „Mégsem", majd A „Másolás", változtatás nélkül menti: A másolata új mise, A nem megy el', () => {
    dialogusok(listabolMegsem);
    megnyitA(listabolMegsem);

    component.openCopyMassDialog(miseA());
    component.onSaveCalendar();

    const misek: any[] = kuldott('masses/1').masses;
    expect(misek.length).toBe(1);
    expect(misek[0]?.id).toBeLessThan(0);
    expect(misek[0]?.title).toBe('Szentmise');
    expect(misek[0]?.startDate).toBe('2027-01-01T10:00:00');
  });
});
