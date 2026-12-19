import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {PeriodService} from '../../services/period.service';
import {SpinnerService} from '../../services/spinner.service';
import {MatSnackBarService} from '../../services/mat-snack-bar.service';
import {UserService} from '../../services/user.service';
import {EditConfirmationService} from '../../services/edit-confirmation.service';
import {Church} from '../../model/church';
import {Mass} from '../../model/mass';
import {Rite} from '../../enum/rites';

/**
 * #436: CLI-generált csonk volt (`should create`), `xdescribe`-bal kikapcsolva.
 *
 * Ez a naptár maga — a rendszer legnagyobb és legkritikusabb komponense. Teljes körű
 * lefedést egyetlen spec nem adhat, de két dolgot itt is érdemes rögzíteni, mert
 * mindkettő ADATVESZTÉSSEL jár, ha elromlik:
 *
 *  1. A MENTETLEN VÁLTOZÁS jelzése. Erre épül a „biztosan elnavigálsz?" figyelmeztetés
 *     (ChurchComponent.handleBeforeUnload). Ha tévesen hamis, a gondnok elnavigál, és a
 *     félórás munkája nyomtalanul elvész — hibaüzenet nélkül.
 *  2. A kategória-szűrő. Alapból MINDEN kategória aktív; ha üresen indulna, a naptár
 *     üresnek látszana, és a felhasználó jóhiszeműen újra felvinné a miséket.
 */
describe('ChurchCalendarComponent', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;

  const templom: Church = {
    id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: [],
  };

  const mise = (id: number): Mass => ({id, churchId: 1, title: 'Szentmise'} as Mass);

  beforeEach(async () => {
    const periodService = jasmine.createSpyObj(
      'PeriodService',
      ['getPeriodNameById', 'getGeneratedPeriodsByPeriodId', 'getPeriodById', 'isEasterPeriod', 'isChristmasPeriod'],
      // A komponens `getValue()`-t hív a generált időszakokon, tehát BehaviorSubject kell,
      // nem sima Observable.
      {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([])},
    );
    periodService.getGeneratedPeriodsByPeriodId.and.returnValue([]);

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

    // Minden teszt inicializált komponenssel dolgozik: enélkül a lebontás hasal el,
    // mert az `ngOnDestroy` olyan feliratkozásokat bontana, amik létre sem jöttek.
    fixture.detectChanges();
  });

  describe('mentetlen változás jelzése', () => {

    it('érintetlen naptárban nincs mentetlen változás', () => {
      expect(component.hasUnsavedChanges).toBeFalse();
    });

    it('módosított mise mentetlen változás', () => {
      component.changes.set(1, mise(1));

      expect(component.hasUnsavedChanges).toBeTrue();
    });

    /**
     * A törlés is mentetlen változás — enélkül a gondnok kitörölne egy misét, elnavigálna
     * figyelmeztetés nélkül, és a mise visszatérne.
     */
    it('törölt mise is mentetlen változás', () => {
      component.deletedMasses = [5];

      expect(component.hasUnsavedChanges).toBeTrue();
    });

    it('törlés és módosítás együtt is jelez', () => {
      component.changes.set(1, mise(1));
      component.deletedMasses = [5];

      expect(component.hasUnsavedChanges).toBeTrue();
    });
  });

  describe('kategória-szűrő', () => {

    /** Üres szűrővel a naptár üresnek LÁTSZANA — pedig tele van misével. */
    it('induláskor minden kategória aktív', () => {
      expect(component.activeFilterCategories.size).toBeGreaterThan(0);
      expect(component.activeFilterCategories.size).toBe(component.categories.length);
    });

    it('minden ismert kategória szerepel a szűrőben', () => {
      for (const kategoria of component.categories) {
        expect(component.activeFilterCategories.has(kategoria))
          .withContext(String(kategoria))
          .toBeTrue();
      }
    });
  });

  /**
   * #921: szűrés arra, ki tartja a misét. Csak ennek a naptárnak a misei közül választ —
   * országos névkeresés szándékosan nincs. A szűrő nem hagyhatja üresen a naptárat úgy,
   * hogy a felhasználó ne tudja, miért.
   */
  describe('celebráns-szűrő (#921)', () => {

    const egyszeri = (id: number, celebrant: string | null): Mass =>
      ({id, churchId: 1, title: 'Szentmise', startDate: '2027-03-07T10:00:00', celebrant} as Mass);

    const szuro = (): HTMLElement | null => fixture.nativeElement.querySelector('.celebrant-filter');

    /** A naptár eseményei — privát állapot, de pont ezt mutatja meg a FullCalendar. */
    const esemenyek = (): any[] => (component as any).calEvents;

    async function misekkel(misek: Mass[]): Promise<void> {
      const periodService = TestBed.inject(PeriodService) as any;
      periodService.generatedPeriods$.next([{
        id: 1, periodId: 1, name: 'Egész év', weight: 1,
        startDate: '2027-01-01', endDate: '2027-12-31', color: '#ccc',
      }]);
      component.masses = new Map(misek.map(m => [m.id!, m]));
      fixture.detectChanges();
      // A `whenStable()` itt nem jó: a betöltés 10 mp-es biztonsági időzítője miatt a zóna
      // sosem nyugszik el. Egy környi várakozás elég, hogy a függő betöltés lefusson.
      await new Promise(kesz => setTimeout(kesz));
    }

    it('név nélküli naptárban nincs szűrő', () => {
      expect(szuro()).toBeNull();
    });

    it('ha van kitöltött név, megjelenik a szűrő', async () => {
      await misekkel([egyszeri(1, 'Pál Ferenc')]);

      expect(szuro()).not.toBeNull();
    });

    it('a szerkesztés alatti változást is számolja, a törölt misét nem', async () => {
      await misekkel([egyszeri(1, 'Pál Ferenc'), egyszeri(2, 'Kovács János')]);
      component.changes.set(3, egyszeri(3, 'Ács Gábor'));
      component.deletedMasses = [2];

      expect(component.celebrantNames()).toEqual(['Ács Gábor', 'Pál Ferenc']);
    });

    it('a kiválasztott névvel csak az ő alkalmai maradnak a naptárban', async () => {
      await misekkel([egyszeri(1, 'Pál Ferenc'), egyszeri(2, 'Kovács János'), egyszeri(3, null)]);

      component.onCelebrantFilterChanged('Pál Ferenc');

      expect(esemenyek().map(e => e.extendedProps?.massId)).toEqual([1]);
    });

    it('szűrő nélkül minden alkalom látszik', async () => {
      await misekkel([egyszeri(1, 'Pál Ferenc'), egyszeri(3, null)]);

      component.onCelebrantFilterChanged(null);

      expect(esemenyek().length).toBe(2);
    });

    /** Ha a szerkesztő épp a szűrt nevet törli, ne maradjon magyarázat nélkül üres a naptár. */
    it('ha a kiválasztott név eltűnik, a szűrő magától kikapcsol', async () => {
      await misekkel([egyszeri(1, 'Pál Ferenc'), egyszeri(2, null)]);
      component.onCelebrantFilterChanged('Pál Ferenc');

      component.deletedMasses = [1];
      const kategoria = component.categories[0];
      component.toggleCategory(kategoria);
      component.toggleCategory(kategoria);

      expect(component.celebrantFilter).toBeNull();
      expect(esemenyek().map(e => e.extendedProps?.massId)).toEqual([2]);
    });

    /**
     * A mentés és a javaslat-elfogadás után a naptár újratölt. A kiválasztott név mellett
     * ne jelenjen meg újra minden alkalom.
     */
    it('újratöltés után is csak a kiválasztott név alkalmai látszanak', async () => {
      await misekkel([egyszeri(1, 'Pál Ferenc'), egyszeri(2, 'Kovács János'), egyszeri(3, null)]);
      component.celebrantFilter = 'Pál Ferenc';

      // A `misekkel` függő betöltése még az üres misékkel futott le, ezért kifejezetten
      // újratöltünk, ahogy a mentés (`proceedWithSave`) is.
      component.reLoadCalendar();
      await new Promise(kesz => setTimeout(kesz));

      expect(component.celebrantFilter).toBe('Pál Ferenc');
      expect(esemenyek().map(e => e.extendedProps?.massId)).toEqual([1]);
    });
  });

  /**
   * #921: a „Ki tartja?" mezőt csak a szerkesztő kapja meg. Javaslatnál nem látszik: a
   * szerver úgyis eldobná, és a mező alatti figyelmeztetés a vendégnek nem igaz.
   */
  describe('celebráns mező a dialógusban (#921)', () => {

    function dialogusAdata(): any {
      const nyitas = spyOn(component.dialog, 'open')
        .and.returnValue({afterClosed: () => of(undefined)} as any);
      component.openFullDialog('ADD_NEW_MASS');
      return nyitas.calls.mostRecent().args[1]!.data;
    }

    it('javaslattevő nem kapja meg', () => {
      component.editable = false;
      component.suggestible = true;

      expect(dialogusAdata().canSetCelebrant).toBeFalse();
    });

    it('a szerkesztő megkapja', () => {
      component.editable = true;

      expect(dialogusAdata().canSetCelebrant).toBeTrue();
    });
  });
});
